<?php

namespace Tests\Feature\Duties;

use App\Models\AiProposal;
use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Collaboration\AttachmentService;
use App\Support\Insights\Duties\ContractDuties;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\PlanBook;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\LiteLlmFixtures;

/** البندُ بمقطعه أو لا يُحفظ، والتاريخُ من المقطع أو لا يُكتب، ولا سجلَّ بلا إنسان. و«اسأل Hub» يقرأ حسابَ الشاشة */
class ContractDutiesTest extends AskReadyCase
{
    use DutiesFixture;

    private const TEXT = "عقدُ توريد\nيلتزم الطرف الثاني بتقديم شهادة الصيانة قبل 15 مايو 2027 إلى الطرف الأول.\nويدفع الإيجار الشهري في أول كل شهر ميلادي بلا تأخير.\n";

    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-03-10 09:00', config('app.timezone')));
        Storage::fake('local');
        [$this->co, $this->other] = [$this->alpha, $this->beta];
        foreach ([DutyBook::FEATURE, PlanBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, $this->co->id, true, 'تجربة');
        Settings::put('reports.project_digest_profile', 'general', 'test');
        Http::fake(fn () => Http::response(LiteLlmFixtures::answer(json_encode(['items' => $this->items], JSON_UNESCAPED_UNICODE), LiteLlmFixtures::usage()), 200));
    }

    private function writer(): User
    {
        return $this->person(['contracts' => ['v' => 1], 'obligations' => ['v' => 1, 'a' => 1]], [], ['flags' => [AskPolicy::FLAG => 1]]);
    }

    /** @return array{0: Contract, 1: Attachment} */
    private function signed(User $u): array
    {
        $c = Contract::create(['title' => 'عقدُ التوريد', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري']);
        $this->actingAs($u);
        [$a] = AttachmentService::attach('contracts', (string) $c->id, [UploadedFile::fake()->createWithContent('العقد.txt', self::TEXT)]);

        return [$c, $a];
    }

    public function test_بندٌ_بلا_مقطعٍ_يسقط_وتاريخٌ_مختلَقٌ_يُمحى(): void
    {
        $quote = 'يلتزم الطرف الثاني بتقديم شهادة الصيانة قبل 15 مايو 2027';
        $kept = ContractDuties::proven([
            ['title' => 'شهادةُ الصيانة', 'quote' => $quote, 'due' => '2027-05-15', 'every_months' => null],
            ['title' => 'مختلَق', 'quote' => 'يلتزم الطرف الأول بدفع غرامة قدرها ألف دينار', 'due' => null],
            ['title' => 'بلا مقطع', 'quote' => ''],
            ['title' => 'الإيجار', 'quote' => 'ويدفع الإيجار الشهري في أول كل شهر ميلادي', 'due' => '2027-04-01', 'every_months' => 1],
        ], self::TEXT);
        $this->assertSame(['شهادةُ الصيانة', 'الإيجار'], array_column($kept, 'title'));
        $this->assertSame(['2027-05-15', null], array_column($kept, 'due'));
        $this->assertSame([], ContractDuties::proven([['title' => 'س', 'quote' => $quote, 'due' => null]], 'نصٌّ آخرُ لا يحوي المقطع'));
        $this->assertNull(ContractDuties::proven([['title' => 'س', 'quote' => $quote, 'due' => '2027-06-15']], self::TEXT)[0]['due']);
    }

    public function test_المسودةُ_تنتظر_إنساناً_ويُضاف_المختارُ_وحدَه_مرّة(): void
    {
        $u = $this->writer();
        [$c, $a] = $this->signed($u);
        $this->items = [['title' => 'شهادةُ الصيانة', 'quote' => 'يلتزم الطرف الثاني بتقديم شهادة الصيانة قبل 15 مايو 2027', 'due' => '2027-05-15'], ['title' => 'الإيجار', 'quote' => 'ويدفع الإيجار الشهري في أول كل شهر ميلادي', 'every_months' => 1],
            ['title' => 'غرامةٌ مختلَقة', 'quote' => 'وتُفرض غرامةٌ قدرها ألف دينار عن كل يوم']];
        $this->actingAs($u)->get(route('m.show', ['contracts', $c->id]))->assertOk()->assertSee('استخرج التزاماته');
        $to = route('compliance.contract', $c->id);
        $this->post($to, ['do' => 'draft', 'attachment' => $a->id])->assertSessionHas('ok');
        $p = AiProposal::where('kind', ContractDuties::KIND)->sole();
        $this->assertStringNotContainsString('غرامة', (string) $p->proposed_value);
        $this->assertSame(0, ContractObligation::count());
        $this->get(route('m.show', ['contracts', $c->id]))->assertOk()->assertSee('شهادةُ الصيانة')->assertSee('اقرأ البنود واختر');

        // من لا يضيف التزاماتٍ لا يراها ولا يقرّر، ومن شركةٍ أخرى لا يجدها
        $reader = $this->person(['contracts' => ['v' => 1]]);
        $this->actingAs($reader)->get(route('m.show', ['contracts', $c->id]))->assertOk()->assertDontSee('شهادةُ الصيانة');
        $this->post($to, ['do' => 'apply', 'items' => [0]])->assertNotFound();
        $this->actingAs($this->person(['contracts' => ['v' => 1], 'obligations' => ['v' => 1, 'a' => 1]], [$this->other->id]))->post($to, ['do' => 'apply', 'items' => [0]])->assertNotFound();

        // ومن حُجب عنه ملفُّ العقد لا يقرأ مقاطعَه ولو ملك الإضافة
        $barred = $this->writer();
        \Illuminate\Support\Facades\DB::table('document_access_rules')->insert(['resource_type' => 'attachment', 'resource_id' => $a->id, 'principal_type' => 'user', 'principal_id' => $barred->id, 'action' => '*', 'effect' => 'deny',
            'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        \App\Support\Documents\DocumentPolicy::forget((string) $a->id);
        $this->actingAs($barred)->get(route('m.show', ['contracts', $c->id]))->assertOk()->assertDontSee('شهادةُ الصيانة');
        $this->post($to, ['do' => 'apply', 'items' => [0]])->assertNotFound();

        $this->actingAs($u)->post($to, ['do' => 'apply'])->assertSessionHas('err');
        $this->post($to, ['do' => 'apply', 'items' => [0]])->assertSessionHas('ok');
        $o = ContractObligation::sole();
        $this->assertSame(['شهادةُ الصيانة', '2027-05-15', $this->co->id], [$o->title, $o->due->toDateString(), (string) $o->company_id]);
        $this->assertStringContainsString('15 مايو 2027', $o->source);
        $this->post($to, ['do' => 'apply', 'items' => [1]])->assertNotFound();
        $this->assertSame(1, ContractObligation::count());
    }

    public function test_ملفٌّ_حُذف_أو_ميزةٌ_أُطفئت_تُسقط_المسودة(): void
    {
        $u = $this->writer();
        [$c, $a] = $this->signed($u);
        $this->items = [['title' => 'الإيجار', 'quote' => 'ويدفع الإيجار الشهري في أول كل شهر ميلادي']];
        $this->assertTrue(ContractDuties::draft($u, $c, (string) $a->id)['ok']);
        $this->assertNotNull(ContractDuties::openFor($u, $c));
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'إطفاء');
        $this->assertNull(ContractDuties::openFor($u, $c));
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, true, 'تشغيل');
        $a->delete();
        $this->assertNull(ContractDuties::openFor($u, $c));
        $this->items = [['title' => 'مختلَق', 'quote' => 'نصٌّ ليس في العقد أصلاً ولا فصلاً']];
        [$c2, $a2] = $this->signed($u);
        $this->assertFalse(ContractDuties::draft($u, $c2, (string) $a2->id)['ok']);
        $this->assertNull(ContractDuties::openFor($u, $c2));
    }

    public function test_تاريخٌ_يحتمل_قراءتين_يُترك_فارغاً_ويُقال_حتى_يكتبه_إنسان(): void
    {
        $text = "عقد\nيُسدَّد القسط الأول في 05/03/2027 نقداً لدى الطرف الأول.\nويُسدَّد القسط الثاني في 25/06/2027 نقداً لدى الطرف الأول.\n";
        $this->items = [['title' => 'القسط الأول', 'quote' => 'يُسدَّد القسط الأول في 05/03/2027 نقداً', 'due' => '2027-03-05'], ['title' => 'القسط الثاني', 'quote' => 'ويُسدَّد القسط الثاني في 25/06/2027 نقداً', 'due' => '2027-06-25']];
        $made = function (array $in) use ($text) {
            $u = $this->writer();
            $c = Contract::create(['title' => 'عقدُ الأقساط', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري']);
            $this->actingAs($u);
            [$a] = AttachmentService::attach('contracts', (string) $c->id, [UploadedFile::fake()->createWithContent('الأقساط.txt', $text)]);
            $this->assertTrue(ContractDuties::draft($u, $c, (string) $a->id)['ok']);
            $this->get(route('m.show', ['contracts', $c->id]))->assertOk()->assertSee('name="due[0]" value=""', false)->assertSee('name="due[1]" value="2027-06-25"', false)
                ->assertSee((string) ContractDuties::stored(ContractDuties::openFor($u, $c))['items'][0]['unsure']);
            $this->post(route('compliance.contract', $c->id), ['do' => 'apply', 'items' => [0, 1]] + $in)->assertSessionHas('ok');

            return ContractObligation::where('contract_id', $c->id)->orderBy('title')->get()->map(fn ($o) => $o->due?->toDateString())->all();
        };
        $this->assertSame([null, '2027-06-25'], $made([]));
        $this->assertSame([null, '2027-06-25'], $made(['due' => [0 => '', 1 => '2027-06-25']]));
        $this->assertSame(['2027-05-03', '2027-06-25'], $made(['due' => [0 => '2027-05-03']]));
    }

    public function test_جوابٌ_جمع_الوحدتين_لا_يبقى_لمن_سُحبت_منه_إحداهما(): void
    {
        $u = $this->person(['compliance' => ['v' => 1], 'obligations' => ['v' => 1]], [], ['flags' => [AskPolicy::FLAG => 1]]);
        $one = $this->person(['compliance' => ['v' => 1]], [], ['flags' => [AskPolicy::FLAG => 1]]);
        $this->duty(['title' => 'رخصة', 'due' => '2027-03-01']);
        $tool = new \App\Support\Ai\Ask\Tools\DutiesLateTool();
        [$both, $half] = [$tool->run($u, [])->seen, $tool->run($one, [])->seen];
        $this->assertTrue($tool->stillVisible($u, $both));
        $this->assertTrue($tool->stillVisible($one, $half));
        $this->assertFalse($tool->stillVisible($one, $both));
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'س');
        $this->assertFalse($tool->stillVisible($u, $both));
    }

    public function test_اسأل_hub_يقرأ_حسابَ_الشاشة_بلا_رأيٍ_قانونيّ(): void
    {
        $this->duty(['title' => 'رخصةُ البلدية', 'due' => '2027-03-01', 'status' => 'ملتزم']);
        $this->duty(['title' => 'سرُّ باء', 'due' => '2027-03-01', 'company_id' => $this->beta->id]);
        $this->risk(['title' => 'توقّفُ المورّد', 'exposure' => '5000.000', 'exposure_cur' => 'د.ك']);
        $this->risk(['title' => 'خطرٌ بلا مبلغ', 'severity' => 'حرجة']);
        $this->approved($this->plan(), $this->owner);

        $r = AskTools::run('hub_duties_late', [], $this->asker);
        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame(['رخصةُ البلدية', 'متأخر', -9], [$r['rows'][0]['duty'], $r['rows'][0]['state'], $r['rows'][0]['days_left']]);
        $this->assertCount(1, $r['rows']);
        $this->assertStringContainsString('لا تُفتِ قانونيّاً', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame((string) DutyBook::counts(DutyBook::forReader($this->asker, $this->co->id))['late'], $r['measured'][0]['value']);
        $this->actingAs($this->asker)->get($r['measured'][0]['source'])->assertOk()->assertSee('رخصةُ البلدية');

        $k = AskTools::run('hub_top_risks', [], $this->asker);
        $this->assertTrue($k['ok'], (string) $k['error']);
        $this->assertSame(['خطرٌ بلا مبلغ', null], [$k['rows'][0]['risk'], $k['rows'][0]['exposure']]);
        $this->assertSame(['2', '1', '5000.000'], array_column($k['measured'], 'value'));
        $this->assertTrue(AskTools::run('hub_recovery_plans', [], $this->asker)['ok']);

        $none = $this->scopedUser('none@ask.local', [$this->alpha->id], ['tasks']);
        foreach (['hub_duties_late', 'hub_top_risks', 'hub_recovery_plans'] as $t) {
            $this->assertFalse(AskTools::run($t, [], $none)['ok']);
            $this->assertSame([], array_column(AskTools::run($t, ['company' => 'شركةُ باء'], $this->asker)['rows'], 'duty'));
        }
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'إطفاء');
        $this->assertFalse(AskTools::run('hub_duties_late', [], $this->asker)['ok']);
    }
}
