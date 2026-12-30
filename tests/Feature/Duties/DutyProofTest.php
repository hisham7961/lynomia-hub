<?php

namespace Tests\Feature\Duties;

use App\Models\Attachment;
use App\Models\ComplianceItem;
use App\Models\EvidenceLink;
use App\Models\Setting;
use App\Models\WorkCalendar;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\DutyScreen;
use App\Support\Insights\Duties\RiskBook;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** الدليلُ يُرفع فتتغيّر الحالة، ويسقط فتعود. ولا يعبر شركةً ولا يُسمّى لمن لا يراه */
class DutyProofTest extends TestCase
{
    use DutiesFixture;

    private const M = ['compliance' => ['v' => 1, 'a' => 1, 'e' => 1], 'obligations' => ['v' => 1], 'issues' => ['v' => 1, 'a' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootDuties();
    }

    private function state(ComplianceItem $d): string
    {
        return DutyBook::one($this->owner, 'compliance', $d->fresh())['state'];
    }

    public function test_رفعُ_الدليل_يغيّر_الحالة_وسحبُه_وحذفُ_ملفّه_يعيدها(): void
    {
        $u = $this->person(self::M);
        $d = $this->duty(['status' => 'ملتزم']);
        $this->assertSame(DutyJudge::NONE, $this->state($d));
        $this->actingAs($u)->get(route('m.show', ['compliance', $d->id]))->assertOk()->assertSee('بلا دليل')->assertSee('مكتوبٌ «ملتزم» بلا دليلٍ يثبته')->assertSee('ارفع دليلاً');

        $to = route('compliance.proof', ['compliance', $d->id]);
        $bytes = "%PDF-1.4\nرخصة";
        $copy = fn () => \Illuminate\Http\UploadedFile::fake()->createWithContent('رخصة.pdf', $bytes);
        $this->post($to, ['do' => 'file', 'file' => $copy(), 'issued_at' => '2027-03-01', 'valid_until' => '2028-02-28', 'next_due' => '2028-02-28'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(DutyJudge::OK, $this->state($d));
        $this->assertSame('2028-02-28', $d->fresh()->due->toDateString());
        $this->assertSame('ملتزم', $d->fresh()->status, 'ما كُتب يبقى كما كُتب');
        $this->get(route('m.show', ['compliance', $d->id]))->assertOk()->assertSee('رخصة.pdf')->assertDontSee('بلا دليلٍ يثبته');
        $this->assertDatabaseHas('audits', ['action' => 'دليل', 'record_id' => $d->id]);

        $this->post($to, ['do' => 'file', 'file' => $copy(), 'issued_at' => '2027-03-01', 'valid_until' => '2028-02-28'])->assertSessionHasErrors('file');
        $e = EvidenceLink::sole();
        $this->post($to, ['do' => 'withdraw', 'evidence' => $e->id])->assertRedirect();
        $this->assertSame(DutyJudge::NONE, $this->state($d));

        $this->post($to, ['do' => 'file', 'file' => $this->paper('أخرى.pdf'), 'valid_until' => '2028-02-28'])->assertSessionHasNoErrors();
        $this->assertSame(DutyJudge::OK, $this->state($d));
        Attachment::where('original_name', 'أخرى.pdf')->sole()->delete();
        $this->assertSame(DutyJudge::NONE, $this->state($d));
    }

    public function test_سجلٌّ_من_شركةٍ_أخرى_لا_يكون_دليلاً_ولا_القارئُ_يُسند(): void
    {
        $d = $this->duty();
        $foreign = $this->duty(['company_id' => $this->other->id, 'title' => 'سرُّ التلّ']);
        $to = route('compliance.proof', ['compliance', $d->id]);
        $this->actingAs($this->person(self::M))->post($to, ['do' => 'link', 'link' => route('m.show', ['compliance', $foreign->id])])->assertSessionHasErrors();
        $this->actingAs($this->owner)->post($to, ['do' => 'link', 'link' => route('m.show', ['compliance', $foreign->id])])->assertSessionHasErrors();
        $this->assertSame(0, EvidenceLink::count());

        $reads = $this->person(['compliance' => ['v' => 1]]);
        $this->actingAs($reads)->post($to, ['do' => 'file', 'file' => $this->paper()])->assertForbidden();
        $this->actingAs($this->person(self::M, [$this->other->id]))->post($to, ['do' => 'file', 'file' => $this->paper()])->assertNotFound();
        // من يُرفق ولا يعدّل يُسند ولا ينقل الموعد
        $attach = $this->person(['compliance' => ['v' => 1, 'attach' => 1]]);
        $this->actingAs($attach)->post($to, ['do' => 'file', 'file' => $this->paper(), 'next_due' => '2028-01-01'])->assertForbidden();
        $this->assertSame([0, 0], [EvidenceLink::count(), Attachment::count()], 'رُفض النقلُ فلا يبقى نصفُ العمل');
        $this->actingAs($attach)->post($to, ['do' => 'file', 'file' => $this->paper(), 'valid_until' => '2028-01-01'])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(1, EvidenceLink::count());
        // والمطفأةُ لا بابَ فيها
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $foreign->id]), ['do' => 'file', 'file' => $this->paper()])->assertForbidden();
    }

    public function test_وثيقةٌ_لا_يراها_القارئ_لا_يظهر_اسمُها_والحالةُ_واحدة(): void
    {
        $d = $this->duty();
        $this->actingAs($this->owner)->post(route('compliance.proof', ['compliance', $d->id]), ['do' => 'file', 'file' => $this->paper('عقدُ-التسوية-السرّيّ.pdf'), 'valid_until' => '2028-02-28', 'note' => 'ملاحظة'])->assertSessionHasNoErrors();
        $u = $this->person(['compliance' => ['v' => 1]]);
        $a = Attachment::sole();
        DB::table('document_access_rules')->insert(['resource_type' => 'attachment', 'resource_id' => $a->id, 'principal_type' => 'user', 'principal_id' => $u->id, 'action' => '*', 'effect' => 'deny',
            'created_by' => $this->owner->id, 'created_at' => now(), 'updated_at' => now()]);
        \App\Support\Documents\DocumentPolicy::forget((string) $a->id);
        $seen = \App\Support\Documents\DocumentPolicy::listable($u, $a);
        $html = $this->actingAs($u)->get(route('m.show', ['compliance', $d->id]))->assertOk()->getContent();
        $this->assertFalse($seen, 'الوثيقةُ السرّيّةُ ليست له');
        $this->assertStringNotContainsString('عقدُ-التسوية-السرّيّ', $html);
        $this->assertStringContainsString('وله دليلٌ لا تسمح صلاحيتُك بعرضه', $html);
        $this->assertSame(DutyJudge::OK, DutyBook::forReader($u, $this->co->id)[0]['state']);
    }

    public function test_العزلُ_والإطفاءُ_والحقلُ_المحجوب(): void
    {
        $this->duty(['title' => 'رخصةُ الواحة', 'due' => '2027-03-01']);
        $this->duty(['title' => 'رخصةُ التلّ', 'due' => '2027-03-01', 'company_id' => $this->other->id]);
        $this->risk(['title' => 'خطرُ الواحة', 'exposure' => '777123.500', 'exposure_cur' => 'د.ك', 'review_on' => '2027-03-01']);
        $u = $this->person(self::M, [$this->co->id, $this->other->id]);
        $board = route('compliance.board', ['company' => $this->co->id]);
        $this->actingAs($u)->get($board)->assertOk()->assertSee('يحتاج قراراً هذا الأسبوع')->assertSee('رخصةُ الواحة')->assertSee('خطرُ الواحة');
        $this->get(route('compliance.board', ['company' => $this->other->id]))->assertNotFound();
        $this->assertSame([], DutyBook::forReader($u, $this->other->id));
        $this->assertSame([], RiskBook::forReader($u, $this->other->id));

        // شركةٌ أخرى، ودورٌ بلا الوحدة، والعميل
        $far = $this->person(self::M, [$this->other->id]);
        $this->assertSame([[], [], []], [DutyBook::forReader($far, $this->co->id), RiskBook::forReader($far, $this->co->id), DutyScreen::companies($far)]);
        $this->assertSame([[], [], []], [DutyBook::companies($far, [$this->co->id]), RiskBook::companies($far, [$this->co->id]), \App\Support\Insights\Duties\PlanBook::companies($this->person(['policies' => ['v' => 1]], [$this->other->id]), [$this->co->id])]);
        // قارئُ الالتزامات النظاميّة لا يرى تعهّداتِ العقود، ومحدودُ المشاريع لا يرى خطرَ مشروعٍ ليس له
        $c = \App\Models\Contract::create(['title' => 'عقد', 'type' => 'توريد', 'company_id' => $this->co->id]);
        \App\Models\ContractObligation::create(['title' => 'تعهّدٌ في عقد', 'contract_id' => $c->id, 'company_id' => $this->co->id, 'due' => '2027-03-01']);
        $this->assertSame(['رخصةُ الواحة'], array_column(DutyBook::forReader($this->person(['compliance' => ['v' => 1]]), $this->co->id), 'title'));
        $this->assertCount(2, DutyBook::forReader($u, $this->co->id));
        $far2 = \App\Models\Project::create(['name' => 'مشروعٌ ليس له', 'company_id' => $this->co->id]);
        $this->risk(['title' => 'خطرُ مشروعٍ آخر', 'project_id' => $far2->id]);
        $this->assertContains('خطرُ مشروعٍ آخر', array_column(RiskBook::forReader($u, $this->co->id), 'title'));
        $this->assertNotContains('خطرُ مشروعٍ آخر', array_column(RiskBook::forReader($this->person(self::M, [], ['scope' => 'proj']), $this->co->id), 'title'));
        $none = $this->person(['tasks' => ['v' => 1]]);
        $this->assertSame([], DutyScreen::companies($none));
        $this->actingAs($none)->get($board)->assertForbidden();
        // من يرى المخاطرَ وحدَها لا يرى الالتزامات
        $risky = $this->person(['issues' => ['v' => 1]]);
        $this->actingAs($risky)->get($board)->assertOk()->assertSee('خطرُ الواحة')->assertDontSee('رخصةُ الواحة');

        // المبلغُ المحجوب
        $masked = $this->person(self::M, [], ['field_rules' => ['issues' => ['exposure' => 'hide', 'title' => 'hide']]]);
        $html = $this->actingAs($masked)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'risks']))->assertOk()->getContent();
        $this->assertMaskedValueAbsent($html, '777,123');
        $this->assertStringNotContainsString('خطرُ الواحة', $html);

        // الإطفاء
        CompanyFeatures::set($this->owner, DutyBook::FEATURE, $this->co->id, false, 'إطفاء');
        $this->assertSame([], DutyBook::forReader($u, $this->co->id));
        $this->actingAs($this->owner)->get(route('m.show', ['compliance', ComplianceItem::where('title', 'رخصةُ الواحة')->sole()->id]))->assertOk()->assertDontSee('الدليل والحالة');
    }

    public function test_التقويمُ_يكتبه_المالكُ_وحدَه_ويحرّك_الموعد_ولا_يمسّ_الرواتب(): void
    {
        $weekend = Setting::where('key', 'cost.weekend')->value('value');
        $d = $this->duty(['due' => '2027-04-02']); // جمعة
        $to = route('compliance.calendar');
        $in = ['company' => $this->co->id, 'for' => 'country'];
        $this->actingAs($this->person(self::M))->post($to, $in + ['do' => 'week', 'weekend' => [5, 6]])->assertForbidden();
        $this->actingAs($this->owner)->post($to, $in + ['do' => 'week', 'weekend' => [5, 6], 'move_rule' => 'next'])->assertSessionHasNoErrors();
        // لا تُعلن سنةٌ بلا عطلةٍ مكتوبة، ولا بلا مرجع
        $this->post($to, $in + ['do' => 'year', 'year' => 2027, 'source' => 'الجريدة الرسمية'])->assertSessionHasErrors('year');
        $this->post($to, $in + ['do' => 'add', 'name' => 'عطلةٌ كتبها المالك', 'from' => '2027-04-04', 'to' => '2027-04-05'])->assertSessionHasNoErrors();
        $this->post($to, $in + ['do' => 'year', 'year' => 2027])->assertSessionHasErrors('source');
        $this->assertSame('2027-04-02', DutyBook::one($this->owner, 'compliance', $d)['deadline']);
        $this->post($to, $in + ['do' => 'year', 'year' => 2027, 'source' => 'الجريدة الرسمية'])->assertSessionHasNoErrors();
        $this->assertSame('2027-04-06', DutyBook::one($this->owner, 'compliance', $d)['deadline']);
        $this->assertSame('2027-04-02', $d->fresh()->due->toDateString(), 'المكتوبُ لا يتغيّر');
        $this->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'calendar']))->assertOk()->assertSee('عطلةٌ كتبها المالك')->assertSee('لا يغيّر الإجازاتِ ولا الدوامَ ولا الرواتب');
        $this->assertSame($weekend, Setting::where('key', 'cost.weekend')->value('value'));
        // تقويمُ الشركة يغلب بلدَها
        $this->post($to, ['company' => $this->co->id, 'for' => 'company', 'do' => 'week', 'weekend' => [], 'move_rule' => 'none'])->assertSessionHasNoErrors();
        $this->assertSame('2027-04-02', DutyBook::one($this->owner, 'compliance', $d)['deadline']);
        $this->post($to, $in + ['do' => 'drop', 'day' => WorkCalendar::where('scope', 'country:الكويت')->sole()->daysOff()->orderBy('day')->first()->id])->assertRedirect();
        $this->assertSame(1, \App\Models\WorkDayOff::count());
        $this->assertDatabaseHas('audits', ['action' => 'تقويم العمل']);
    }

    public function test_الشاشةُ_تجمع_ما_كثر_في_سطر(): void
    {
        for ($i = 0; $i < 6; $i++) $this->duty(['title' => "بندٌ $i", 'status' => 'ملتزم']);
        $s = DutyScreen::read($this->owner, $this->co->id);
        $this->assertCount(1, $s['week']);
        $this->assertSame('بلا دليل: 6 التزامات', $s['week'][0]['title']);
        foreach (['week', 'duties', 'risks', 'plans', 'procedures', 'calendar'] as $t) $this->actingAs($this->owner)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => $t]))->assertOk();
        $this->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'duties', 'state' => 'late']))->assertOk()->assertSee('لا التزامَ في هذه الحال');
    }
}
