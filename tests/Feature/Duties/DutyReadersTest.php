<?php

namespace Tests\Feature\Duties;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\Document;
use App\Models\EvidenceLink;
use App\Models\Task;
use App\Models\User;
use App\Support\Collaboration\Inbox;
use App\Support\Insights\CeoBoard;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyFollowUp;
use App\Support\Insights\Duties\DutyScreen;
use App\Support\Insights\Duties\DutyWatch;
use App\Support\Insights\Duties\Proof;
use App\Support\Insights\ExpiryRadar;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** الشاشاتُ القائمةُ تقول ما يقوله الحكمُ للشركة المفعَّلة، وتبقى كما هي لغيرها. والدليلُ وما يُقال عنه */
class DutyReadersTest extends TestCase
{
    use DutiesFixture;

    private const M = ['compliance' => ['v' => 1, 'e' => 1], 'obligations' => ['v' => 1, 'e' => 1], 'issues' => ['v' => 1, 'e' => 1], 'files' => ['v' => 1], 'contracts' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    /** @param array<string, mixed> $more */
    private function prove(string $module, $row, array $more): void
    {
        $this->actingAs($this->owner)->post(route('compliance.proof', [$module, $row->id]), ['do' => 'file', 'file' => $this->paper()] + $more)->assertSessionHasNoErrors();
    }

    /** ما تقوله الشاشاتُ الأربعُ عن سجلّات هذه الشركة @return array<string, mixed> */
    private function said(User $u): array
    {
        $this->actingAs($u);
        cache()->flush();
        $gov = collect(CeoBoard::governance())->pluck('n', 'label');
        $in = array_values(array_filter(Inbox::items($u), fn ($i) => in_array($i['kind'], ['compliance', 'obligation'], true)));
        $rad = array_values(array_filter(ExpiryRadar::scan(true, $u), fn ($i) => in_array($i['module'], ['compliance', 'obligations'], true)));

        return ['gov' => [$gov['التزامات نظامية متأخرة'] ?? 0, $gov['التزامات تعاقدية متأخرة'] ?? 0], 'inbox' => collect($in)->pluck('due', 'title')->map(fn ($d) => $d === null ? null : substr((string) $d, 0, 10))->sortKeys()->all(),
            'radar' => collect($rad)->pluck('date', 'name')->sortKeys()->all()];
    }

    public function test_اللوحةُ_والوارد_والرادارُ_بالحكم_حين_يُفعَّل_وبالمكتوب_حين_يُطفأ(): void
    {
        $u = $this->person(self::M);
        $c = Contract::create(['title' => 'عقد', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري']);
        $a = $this->duty(['title' => 'أ ثبت', 'due' => '2027-03-01', 'every_months' => 12, 'owner_id' => $u->id]);
        $this->duty(['title' => 'ب فات', 'due' => '2027-03-02', 'owner_id' => $u->id]);
        $o = ContractObligation::create(['title' => 'ج دفعة', 'contract_id' => $c->id, 'company_id' => $this->co->id, 'due' => '2027-03-03', 'every_months' => 3, 'status' => 'قائم', 'owner_id' => $u->id]);
        $this->duty(['title' => 'د ينتهي دليلُه', 'due' => '2027-12-31', 'owner_id' => $u->id]);
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'س');
        $written = ['gov' => [2, 1], 'inbox' => ['أ ثبت' => '2027-03-01', 'ب فات' => '2027-03-02', 'ج دفعة' => '2027-03-03'], 'radar' => ['أ ثبت' => '2027-03-01', 'ب فات' => '2027-03-02', 'ج دفعة' => '2027-03-03']];
        $this->assertSame($written, $this->said($u));

        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, true, 'س');
        $this->prove('compliance', $a, ['issued_at' => '2027-02-20']);
        $this->prove('obligations', $o, ['issued_at' => '2027-03-01']);
        $this->prove('compliance', DB::table('compliance_items')->where('title', 'د ينتهي دليلُه')->first(), ['valid_until' => '2027-03-20']);
        $judged = $this->said($u);
        $this->assertSame([1, 0], $judged['gov']);
        $this->assertSame(['ب فات' => '2027-03-02', 'د ينتهي دليلُه' => '2027-03-20'], $judged['inbox']);
        $this->assertSame(['ب فات' => '2027-03-02', 'د ينتهي دليلُه' => '2027-03-20'], $judged['radar']);
        $this->assertCount(2, array_filter(ExpiryRadar::scan(true, $u), fn ($i) => $i['module'] === 'compliance'), 'التزامٌ مرّتين في الرادار');
        $this->assertSame($judged['radar'], collect(ExpiryRadar::scan(true))->whereIn('module', ['compliance', 'obligations'])->pluck('date', 'name')->sortKeys()->all());

        // والإطفاءُ يعيد ما كان
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'س');
        $written['radar']['د ينتهي دليلُه'] = '2027-03-20';   // من مرفقاته، كما كان الرادارُ يقرؤها
        $this->assertSame($written, $this->said($u));
    }

    public function test_الأتمتةُ_تكتب_متأخر_لغير_المفعَّلة_كما_كانت(): void
    {
        $of = function ($co) {
            $c = Contract::create(['title' => 'عقد', 'type' => 'توريد', 'company_id' => $co->id, 'status' => 'ساري']);

            return ContractObligation::create(['title' => 'دفعة', 'contract_id' => $c->id, 'company_id' => $co->id, 'due' => '2027-03-01', 'status' => 'قائم']);
        };
        [$late, $far, $met] = [$of($this->co), $of($this->other), $of($this->co)];
        $this->prove('obligations', $met, ['issued_at' => '2027-03-01']);
        $this->artisan('hub:automation');
        $this->assertSame(['متأخر', 'متأخر', 'قائم'], [$late->fresh()->status, $far->fresh()->status, $met->fresh()->status]);
    }

    public function test_قائمةُ_السجلّ_بالحكم_في_شكليها_وكما_هي_لغير_المفعَّلة(): void
    {
        $this->duty(['title' => 'رخصةُ الواحة', 'status' => 'ملتزم', 'due' => '2027-12-31']);
        $this->actingAs($this->owner);
        foreach (['face', 'table'] as $shape) $this->get(route('m.index', ['compliance', 'shape' => $shape]))->assertOk()->assertSee('بلا دليل');
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'س');
        foreach (['face', 'table'] as $shape) $this->get(route('m.index', ['compliance', 'shape' => $shape]))->assertOk()->assertSee('ملتزم')->assertDontSee('بلا دليل');
    }

    // ── ما يُعدّ دليلاً ──

    private function why(string $id): ?string
    {
        return Proof::of('compliance', [$id])[$id][0]['why'] ?? null;
    }

    public function test_ما_ليس_دليلاً_بسببه_وما_عاد_صالحاً_يعود(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $this->actingAs($this->owner);
        $link = fn ($module, $row, array $more = []) => $this->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'link', 'link' => route('m.show', [$module, $row->id])] + $more);
        $t = Task::create(['title' => 'جدّد', 'company_id' => $this->co->id, 'status' => 'منجزة']);
        $link('tasks', $t)->assertSessionHasErrors('link');
        $this->assertSame(0, EvidenceLink::count());

        $f = Document::create(['name' => 'شهادة', 'company_id' => $this->co->id, 'issue_date' => '2027-01-01', 'expiry' => '2028-06-30']);
        $link('files', $f)->assertSessionHasNoErrors();
        $this->assertNull($this->why($d->id));
        foreach ([['company_id' => $this->other->id, 'صار لشركةٍ أخرى'], ['issue_date' => '2027-08-01', 'لم يبدأ سريانُه بعد: 2027-08-01'], ['expiry' => '2027-03-09', 'انتهت صلاحيته في 2027-03-09'], ['expiry' => null, 'issue_date' => null, Proof::UNDATED]] as $case) {
            $says = array_pop($case);
            $f->fresh()->update($case);
            $this->assertSame($says, $this->why($d->id));
            $f->fresh()->update(['company_id' => $this->co->id, 'issue_date' => '2027-01-01', 'expiry' => '2028-06-30']);
            $this->assertNull($this->why($d->id));
        }
        // وعقدٌ أُسند سارياً ثم أُلغي لا يبقى دليلاً، ولو لم تنتهِ مدّتُه
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري', 'date_start' => '2027-01-01', 'date_end' => '2028-12-31']);
        $other = $this->duty(['title' => 'صيانة', 'due' => '2027-12-31']);
        $this->post(route('compliance.proof', ['compliance', $other->id]), ['do' => 'link', 'link' => route('m.show', ['contracts', $c->id])])->assertSessionHasNoErrors();
        $this->assertNull($this->why($other->id));
        DB::table('contracts')->where('id', $c->id)->update(['status' => 'ملغي']);
        $this->assertStringStartsWith('سجلٌّ لا يُثبت', (string) $this->why($other->id));
        $this->get(route('m.show', ['compliance', $d->id]))->assertOk()->assertSee('دليلُه سارٍ حتى 2028-06-30');
    }

    public function test_الملفُّ_المفقودُ_يسقط_في_الرصد_اليوميّ_ويعود_إن_عاد_ولا_يُسأل_القرصُ_في_القائمة(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $this->prove('compliance', $d, ['valid_until' => '2028-12-31']);
        $a = Attachment::sole();
        $e = fn () => EvidenceLink::sole();
        $this->assertTrue($e()->file_found);
        $bytes = Storage::disk('local')->get($a->path);
        Storage::disk('local')->delete($a->path);
        $this->assertSame('ok', DutyBook::forCompany($this->co->id)[0]['state'], 'القائمةُ لا تسأل القرص');
        $this->travel(1)->days();
        (new DutyWatch())->check($this->co->id);
        $this->assertSame([false, '2027-03-11'], [$e()->file_found, $e()->file_checked_on->toDateString()]);
        $this->assertSame('none', DutyBook::forCompany($this->co->id)[0]['state']);
        $this->get(route('m.show', ['compliance', $d->id]))->assertOk()->assertSee('الملفُّ غيرُ موجودٍ على القرص');
        Storage::disk('local')->put($a->path, $bytes);
        (new DutyWatch())->check($this->co->id);
        $this->assertSame('ok', DutyBook::forCompany($this->co->id)[0]['state']);
        // وقرصٌ لا يُبلَغ ليس ملفّاً مفقوداً
        DB::table('attachments')->update(['disk' => 'لا-قرص']);
        (new DutyWatch())->check($this->co->id);
        $this->assertTrue($e()->file_found);
    }

    // ── السحب ──

    public function test_السحبُ_لمن_أسنده_أو_لمن_يعدّل_وبأثره(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $v = $this->person(['compliance' => ['v' => 1, 'attach' => 1]]);
        $to = route('compliance.proof', ['compliance', $d->id]);
        $this->prove('compliance', $d, ['valid_until' => '2028-12-31']);
        $this->actingAs($v)->get(route('m.show', ['compliance', $d->id]))->assertOk()->assertDontSee('اسحبه');
        $this->post($to, ['do' => 'withdraw', 'evidence' => EvidenceLink::sole()->id])->assertForbidden();
        $this->post($to, ['do' => 'file', 'file' => $this->paper(), 'valid_until' => '2028-01-01'])->assertSessionHasNoErrors();
        $mine = EvidenceLink::where('added_by', $v->id)->sole();
        $this->get(route('m.show', ['compliance', $d->id]))->assertSee('اسحبه');
        $this->post($to, ['do' => 'withdraw', 'evidence' => $mine->id])->assertSessionHasNoErrors();
        $this->assertSame($v->id, $mine->fresh()->withdrawn_by);
        $this->assertSame(1, DB::table('audits')->where('module', 'compliance')->where('record_id', $d->id)->where('user_id', $v->id)->where('action', 'دليل')->where('name', 'like', 'سحب%')->count());
        $e = $this->person(['compliance' => ['v' => 1, 'e' => 1]]);
        $this->actingAs($e)->post($to, ['do' => 'withdraw', 'evidence' => EvidenceLink::whereNull('withdrawn_at')->sole()->id])->assertSessionHasNoErrors();
        $this->assertSame(0, EvidenceLink::whereNull('withdrawn_at')->count());
    }

    // ── الحجب ──

    public function test_تاريخُ_دليلٍ_محجوبٍ_لا_يُقال_في_شاشةٍ_ولا_جوالٍ_ولا_تنبيه_ولا_وارد(): void
    {
        $u = $this->person(['compliance' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1]]);
        $d = $this->duty(['title' => 'رخصةُ المتجر', 'due' => null, 'owner_id' => $u->id]);
        $f = Document::create(['name' => 'سرُّ الشهادة', 'company_id' => $this->co->id, 'expiry' => '2027-03-23']);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'link', 'link' => route('m.show', ['files', $f->id])])->assertSessionHasNoErrors();
        $this->assertSame('2027-03-23', DutyBook::forReader($this->owner, $this->co->id)[0]['deadline']);
        $x = DutyBook::forReader($u, $this->co->id)[0];
        $this->assertSame(['soon', null, null, 'له دليلٌ سارٍ لا يظهر لحسابك'], [$x['state'], $x['deadline'], $x['days'], $x['why']]);
        $this->assertArrayNotHasKey('by', $x);
        (new DutyWatch())->check($this->co->id);
        $this->actingAs($u);
        $texts = [DB::table('notifications_hub')->where('user_id', $u->id)->value('text'), json_encode(DB::table('alert_instances')->get(), JSON_UNESCAPED_UNICODE), json_encode(Inbox::items($u), JSON_UNESCAPED_UNICODE), json_encode(ExpiryRadar::scan(true, $u)),
            $this->get(route('m.show', ['compliance', $d->id]))->assertOk()->getContent(), $this->get(route('m.index', 'compliance'))->assertOk()->getContent()];
        $this->assertStringContainsString('رخصةُ المتجر', (string) $texts[0]);
        foreach ($texts as $i => $t) $this->assertStringNotContainsString('2027-03-23', (string) $t, "موضع {$i}");
    }

    // ── هذا الأسبوع والمهمّة ──

    public function test_ما_هو_بلا_دليلٍ_داخل_مهلته_يسبق_ما_له_دليل_والمطلوبُ_لمن_يملكه(): void
    {
        $u = $this->person(self::M);
        $soon = $this->duty(['title' => 'أ له دليل', 'due' => '2027-03-12']);
        $this->prove('compliance', $soon, ['valid_until' => '2027-03-12']);
        $this->duty(['title' => 'ب بلا دليل', 'due' => '2027-04-05']);
        $this->duty(['title' => 'ج فات', 'due' => '2027-03-01']);
        $this->duty(['title' => 'د بعيد', 'due' => '2027-11-01']);
        $week = DutyScreen::read($u, $this->co->id)['week'];
        $this->assertSame(['ج فات', 'ب بلا دليل', 'أ له دليل', 'وغيرُها بلا دليل: التزام واحد'], array_column($week, 'title'));
        $see = $this->actingAs($u)->get(route('compliance.board', ['company' => $this->co->id]))->assertOk();
        $see->assertSee('المطلوب')->assertSee('<a href="' . $week[1]['do'] . '">', false);
        $this->assertStringEndsWith('#proof', (string) $week[1]['do']);
        $this->actingAs($this->person(['compliance' => ['v' => 1]]))->get(route('compliance.board', ['company' => $this->co->id]))->assertOk()->assertSee('ب بلا دليل')->assertDontSee('المطلوب');
        (new DutyWatch())->check($this->co->id);
        $this->assertSame(1, DB::table('alert_instances')->where('title', 'يقترب موعدُه بلا دليل: ب بلا دليل')->count());
        $body = (new DutyFollowUp())->state($u, $this->co->id)['draft']['body'];
        foreach (['متأخّرة: 1', 'بلا دليل: 1', 'يقترب موعدُها: 1'] as $x) $this->assertStringContainsString($x, $body);
    }

    public function test_القائمةُ_بصفحات_ولا_يضيع_صفّ(): void
    {
        for ($i = 1; $i <= 55; $i++) $this->duty(['title' => sprintf('بند-%03d', $i), 'due' => '2027-12-01']);
        $this->actingAs($this->owner);
        $seen = [];
        foreach ([1 => 50, 2 => 5] as $page => $n) {
            $html = $this->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'duties', 'page' => $page]))->assertOk()->getContent();
            preg_match_all('/بند-\d{3}/u', $html, $m);
            $this->assertCount($n, array_unique($m[0]));
            $seen = [...$seen, ...array_unique($m[0])];
        }
        $this->assertCount(55, array_unique($seen));
    }

    public function test_أثرُ_الاقتراح_باسمٍ_عربيّ(): void
    {
        $d = $this->duty();
        foreach (['ai.proposal.apply', 'ai.proposal.reject'] as $k) hub_audit($k, 'compliance', $d->id, 'س');
        $this->actingAs($this->owner)->get(route('m.show', ['compliance', $d->id]))->assertOk()->assertSee('تطبيق اقتراح')->assertSee('رفض اقتراح')->assertDontSee('ai.proposal');
    }
}
