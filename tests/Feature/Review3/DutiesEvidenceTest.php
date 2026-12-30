<?php

namespace Tests\Feature\Review3;

use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractObligation;
use App\Models\Document;
use App\Models\EvidenceLink;
use App\Models\Task;
use App\Support\Insights\CeoBoard;
use App\Support\Insights\Compliance;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyFollowUp;
use App\Support\Insights\Duties\DutyWatch;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Duties\DutiesFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّة: «ملتزم» بدليلٍ سارٍ وحدَه، والرصدُ والعزل */
class DutiesEvidenceTest extends TestCase
{
    use DutiesFixture;

    private const M = ['compliance' => ['v' => 1, 'e' => 1], 'obligations' => ['v' => 1, 'e' => 1], 'issues' => ['v' => 1, 'e' => 1], 'files' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    private function state(string $id): array
    {
        return collect(DutyBook::forCompany($this->co->id))->firstWhere('id', $id);
    }

    private function link($u, $d, string $module, $row, array $more = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'link', 'link' => route('m.show', [$module, $row->id])] + $more);
    }

    private function doc(array $a = []): Document
    {
        return Document::create($a + ['name' => 'شهادة', 'company_id' => $this->co->id]);
    }

    public function test_وثيقةٌ_نُقلت_إلى_شركةٍ_أخرى_لا_تبقى_دليلاً(): void
    {
        $d = $this->duty();
        $f = $this->doc(['expiry' => '2027-12-31']);
        $this->link($this->owner, $d, 'files', $f)->assertSessionHasNoErrors();
        $this->assertSame('ok', $this->state($d->id)['state']);
        $f->update(['company_id' => $this->other->id]);
        $this->assertNotSame('ok', $this->state($d->id)['state'], 'الدليلُ صار لشركةٍ أخرى والحالةُ «ملتزم»');
    }

    public function test_وثيقةٌ_يبدأ_سريانُها_مستقبلاً_لا_تثبت_اليوم(): void
    {
        $d = $this->duty(['due' => '2027-06-30']);
        $f = $this->doc(['issue_date' => '2027-09-01', 'expiry' => '2028-09-01']);
        $this->link($this->owner, $d, 'files', $f)->assertSessionHasNoErrors();
        $this->assertNotSame('ok', $this->state($d->id)['state'], 'وثيقةٌ تصدر في سبتمبر أثبتت اليوم');
    }

    public function test_انتهاءُ_الوثيقة_المسجَّل_يغلب_تاريخاً_أبعد_كُتب_عند_الإسناد(): void
    {
        $d = $this->duty(['due' => '2027-06-30']);
        $f = $this->doc(['expiry' => '2027-01-31']);
        $this->link($this->owner, $d, 'files', $f, ['valid_until' => '2030-01-01'])->assertSessionHasNoErrors();
        $this->assertNotSame('ok', $this->state($d->id)['state'], 'الوثيقةُ منتهيةٌ في سجلّها والحالةُ «ملتزم»');
    }

    public function test_ملفٌّ_بلا_أيّ_تاريخ_لا_يصير_التزاماً(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper()])->assertSessionHasNoErrors();
        $this->assertNotSame('ok', $this->state($d->id)['state'], 'لم يُكتب تاريخُ وثيقةٍ ولا سريان، والشاشةُ تطلب التاريخَ ليُعتدّ به');
    }

    public function test_مهمّةٌ_مفتوحةٌ_ليست_دليلَ_التزام(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $t = Task::create(['title' => 'جدّد الرخصة', 'company_id' => $this->co->id, 'status' => 'جديدة']);
        $this->link($this->owner, $d, 'tasks', $t);
        $this->assertNotSame('ok', $this->state($d->id)['state'], 'مهمّةٌ تقول «جدّد الرخصة» جعلت الرخصةَ «ملتزم»');
    }

    public function test_ملفٌّ_مُسح_من_القرص_لا_يفتحه_أحد(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper(), 'valid_until' => '2028-12-31'])->assertSessionHasNoErrors();
        $a = Attachment::sole();
        Storage::disk('local')->delete($a->path);
        $this->actingAs($this->owner)->get(route('att.dl', $a->id))->assertNotFound();
        $this->assertNotSame('ok', $this->state($d->id)['state']);
    }

    public function test_دورةٌ_جديدةٌ_لا_يثبتها_دليلُ_السابقة_بلا_دورية(): void
    {
        $d = $this->duty(['due' => '2027-03-01']);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper(), 'issued_at' => '2027-02-25'])->assertSessionHasNoErrors();
        $d->fresh()->update(['due' => '2028-03-01']);
        $this->travelTo('2028-01-20 09:00');
        $this->assertNotContains($this->state($d->id)['state'], ['ok'], 'إيصالُ فبراير ٢٠٢٧ يثبت موعدَ مارس ٢٠٢٨');
    }

    public function test_مشاهدٌ_له_الإرفاق_لا_يسحب_دليلَ_غيره(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper(), 'valid_until' => '2028-12-31'])->assertSessionHasNoErrors();
        $v = $this->person(['compliance' => ['v' => 1, 'attach' => 1]]);
        $this->actingAs($v)->delete(route('att.destroy', Attachment::sole()->id))->assertForbidden();
        $this->actingAs($v)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'withdraw', 'evidence' => EvidenceLink::sole()->id]);
        $this->assertTrue(EvidenceLink::sole()->withdrawn_at === null, 'من لا يحذف الملفَّ سحبه دليلاً، فصار الالتزامُ بلا دليل');
    }

    public function test_ضغطتان_على_رفع_الدليل_صفٌّ_واحد(): void
    {
        $d = $this->duty(['due' => '2027-12-31']);
        $f = $this->paper();
        foreach ([1, 2] as $x) $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $f, 'valid_until' => '2028-12-31']);
        $this->assertSame([1, 1], [Attachment::count(), EvidenceLink::count()]);
    }

    // ── الشاشاتُ القائمة ──

    public function test_لوحةُ_المالك_لا_تعدّ_متأخّراً_ما_حكمت_شاشتُه_بأنه_ملتزم(): void
    {
        $d = $this->duty(['due' => '2027-03-01', 'every_months' => 12]);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper(), 'issued_at' => '2027-02-25'])->assertSessionHasNoErrors();
        $this->assertSame('ok', $this->state($d->id)['state']);
        $this->actingAs($this->owner);
        $this->assertSame([], collect(CeoBoard::governance())->where('label', 'التزامات نظامية متأخرة')->pluck('n')->all(), 'لوحةُ المالك تقول متأخّر');
    }

    public function test_قائمةُ_السجلّ_لا_تعرض_ملتزم_بلا_دليل_لشركةٍ_مفعَّلة(): void
    {
        $this->duty(['title' => 'رخصةٌ بلا دليل', 'status' => 'ملتزم', 'due' => '2027-12-31']);
        $html = $this->actingAs($this->owner)->get(route('m.index', 'compliance'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/رخصةٌ بلا دليل/u', $html));
        $this->assertTrue(str_contains(str_replace('رخصةٌ بلا دليل', '', strip_tags($html)), 'بلا دليل'), 'القائمةُ تعرض «ملتزم» خضراء ولا تقول إنّه بلا دليل');
    }

    public function test_التزامُ_عقدٍ_له_دليلٌ_لا_تكتبه_الأتمتةُ_متأخراً(): void
    {
        $c = Contract::create(['title' => 'عقد', 'type' => 'توريد', 'company_id' => $this->co->id, 'status' => 'ساري']);
        $o = ContractObligation::create(['title' => 'دفعةُ الربع', 'contract_id' => $c->id, 'company_id' => $this->co->id, 'due' => '2027-03-01', 'every_months' => 3, 'status' => 'قائم']);
        $this->actingAs($this->owner)->post(route('compliance.proof', ['obligations', $o->id]), ['do' => 'file', 'file' => $this->paper(), 'issued_at' => '2027-02-28'])->assertSessionHasNoErrors();
        $this->assertSame('ok', $this->state($o->id)['state']);
        $this->artisan('hub:automation');
        $this->assertSame('قائم', $o->fresh()->status);
    }

    // ── الرصد ──

    /** دليلُ العام الماضي بلا انتهاءٍ مكتوب */
    private function proved($d): void
    {
        $f = $this->doc(['name' => 'و' . $d->id]);
        EvidenceLink::create(['module' => 'compliance', 'record_id' => $d->id, 'role' => 'supports', 'kind' => 'record', 'source_module' => 'files', 'source_id' => $f->id, 'digest' => sha1($d->id), 'added_by' => $this->owner->id, 'valid_until' => '2027-12-31']);
    }

    public function test_موعدٌ_غداً_بلا_دليل_يُنبَّه_عليه_قبل_أن_يفوت(): void
    {
        $u = $this->person(self::M);
        $this->duty(['title' => 'إقرارُ الضريبة', 'due' => '2027-03-11', 'owner_id' => $u->id]);
        (new DutyWatch())->check($this->co->id);
        $this->assertSame(1, DB::table('alert_instances')->where('title', 'like', '%إقرارُ الضريبة%')->count(), 'موعدُه غداً ولا دليلَ عليه ولا تنبيه');
    }

    public function test_هذا_الأسبوع_يُسمّي_ما_موعدُه_غداً_بلا_دليل(): void
    {
        $this->duty(['title' => 'إقرارُ الضريبة', 'due' => '2027-03-11']);
        $week = \App\Support\Insights\Duties\DutyScreen::read($this->owner, $this->co->id)['week'];
        $this->assertContains('إقرارُ الضريبة', array_column($week, 'title'), 'ظهر «' . implode('، ', array_column($week, 'title')) . '»');
    }

    public function test_المتأخّرُ_الجديدُ_لا_يُسكته_تسعةٌ_قريبة(): void
    {
        $u = $this->person(self::M);
        for ($i = 0; $i < 12; $i++) $this->proved($this->duty(['title' => "قريب $i", 'due' => '2027-03-25']));
        (new DutyWatch())->check($this->co->id);
        $this->assertSame(10, DB::table('alert_instances')->where('domain', 'compliance')->count());
        $this->duty(['title' => 'رخصةٌ فاتت', 'due' => '2027-03-09', 'owner_id' => $u->id]);
        (new DutyWatch())->check($this->co->id);
        $this->assertSame(1, DB::table('alert_instances')->where('title', 'like', '%رخصةٌ فاتت%')->where('status', '!=', 'resolved')->count(), 'المتأخّرُ لم يُنبَّه عليه لأن القريبَ سبقه');
        $this->assertSame(1, DB::table('notifications_hub')->where('user_id', $u->id)->where('text', 'like', '%رخصةٌ فاتت%')->count());
    }

    public function test_عددُ_المهمّة_المقترحة_هو_عددُ_الشاشة(): void
    {
        $u = $this->person(self::M);
        for ($i = 0; $i < 30; $i++) $this->duty(['title' => "متأخّر $i", 'due' => '2027-03-01']);
        (new DutyWatch())->check($this->co->id);
        $this->assertStringContainsString('30', (new DutyFollowUp())->state($u, $this->co->id)['draft']['body']);
    }

    public function test_أوّلُ_تفعيلٍ_على_ثلاثمئةٍ_قديمة_لا_يُغرق(): void
    {
        $u = $this->person(self::M);
        for ($i = 0; $i < 300; $i++) $this->duty(['title' => "قديم $i", 'due' => '2026-0' . (1 + $i % 9) . '-01']);
        $this->artisan('hub:compliance-watch')->assertSuccessful();
        $this->assertLessThanOrEqual(10, DB::table('notifications_hub')->where('user_id', $u->id)->count());
        $this->assertSame(10, DB::table('alert_instances')->where('domain', 'compliance')->count());
    }

    // ── الحجب ──

    public function test_انتهاءُ_وثيقةٍ_لا_يراها_القارئ_لا_يُقال_له(): void
    {
        $d = $this->duty(['due' => null]);
        $f = $this->doc(['expiry' => '2027-11-23']);
        $this->link($this->owner, $d, 'files', $f)->assertSessionHasNoErrors();
        $u = $this->person(['compliance' => ['v' => 1]]);
        $html = $this->actingAs($u)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'duties']))->assertOk()->getContent();
        $this->assertFalse(str_contains($html, '2027-11-23'), 'شاشةُ من لا يملك الوثائق كتبت تاريخَ انتهائها');
    }

    public function test_مسؤولُ_الامتثال_بلا_العقود_يسأل_عن_التراخيص(): void
    {
        $u = $this->person(['compliance' => ['v' => 1]]);
        $m = new \ReflectionMethod(\App\Support\Ai\Ask\Tools\AskToolRegistry::class, 'schemaFor');
        $this->assertNotNull($m->invoke(\App\Support\Ai\Ask\Tools\AskToolRegistry::current(), new \App\Support\Ai\Ask\Tools\DutiesLateTool(), $u, \App\Support\Ai\Ask\AskTools::catalog($u)) , 'الشاشةُ تفتح له والأداةُ لا');
    }

    public function test_طابورُ_الموافقات_لا_يُلتفّ_عليه_بالدليل(): void
    {
        Settings::put('approval.rules', 'compliance:e', 'test');
        $d = $this->duty(['due' => '2027-12-31']);
        $u = $this->person(self::M);
        $this->actingAs($u)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper(), 'valid_until' => '2028-12-31', 'next_due' => '2028-12-31'])->assertForbidden();
        $this->assertSame('2027-12-31', $d->fresh()->due->toDateString());
        $this->assertSame(0, Attachment::count());
    }
}
