<?php

namespace Tests\Feature\Review36;

use App\Models\Attachment;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\LawRuleVersion;
use App\Models\User;
use App\Support\Ai\Research\Law\PageWords;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\DutyJudge;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Support\Insights\Duties\Proof;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Law\FilingFixture;
use Tests\TestCase;

/** المراجعةُ الثانية للدفعة ٣٦: ما غيّرته الإصلاحات */
class SecondReviewTest extends TestCase
{
    use FilingFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
    }

    private function row(?User $u = null): array
    {
        return FilingBook::forReader($u ?? $this->clerk, (string) $this->co->id)[0];
    }

    private function toSister(): User
    {
        foreach ([FilingBook::FEATURE, DutyBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->sister->id, true, 'تجربة');
        $this->linked($this->entity(['name_ar' => 'كيانُ الشقيقة', 'registration_no' => '99']), $this->sister);
        $this->item->fresh()->update(['company_id' => $this->sister->id]);

        return $this->filer(['v' => 1, 'e' => 1, 'attach' => 1], only: [(string) $this->sister->id]);
    }

    public function test_the_version_page_has_no_merge_marks(): void
    {
        $v = $this->ready();
        $page = (string) $this->actingAs($this->writer)->get(route('law.rules.version', $v->id))->assertOk()->getContent();
        foreach (['<<<<<<<', '&lt;&lt;&lt;&lt;', '>>>>>>> merge', '======='] as $x) $this->assertFalse(str_contains($page, $x), 'في الصفحة علامةُ دمجٍ لم يُحسم: ' . $x);
    }

    // ── سجلٌّ نُقل ──

    public function test_the_new_company_does_not_open_the_paper_and_receipt_of_the_former(): void
    {
        $f = $this->filed();
        $theirs = $this->toSister();
        $receipt = (string) DB::table('evidence_links')->where('id', $f->receipt_id)->value('source_id');
        $got = [];
        foreach (['الورقة' => $f->paper_id, 'الإيصال' => $receipt] as $what => $id) if ($this->actingAs($theirs)->get(route('att.dl', $id))->getStatusCode() === 200) $got[] = $what;
        $this->assertSame([], $got, 'فتحها من لا يصل إلا الشركةَ الجديدة');
    }

    public function test_the_new_company_does_not_read_why_a_filing_of_the_former_was_returned(): void
    {
        FilingDesk::giveBack($this->clerk, $this->waiting(), 'دخلُ الواحة أقلُّ ممّا كُتب');
        $theirs = $this->toSister();
        $page = (string) $this->actingAs($theirs)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->getContent();
        $this->assertFalse(str_contains($page, 'دخلُ الواحة أقلُّ'), 'سببُ الإعادة في الشركة الأولى يُقرأ في خطِّ السجلّ الزمنيّ');
    }

    public function test_the_receipt_of_the_former_company_does_not_prove_the_duty_of_the_new(): void
    {
        $this->filed();
        $this->toSister();
        $d = collect(DutyBook::forReader($this->owner, (string) $this->sister->id))->firstWhere('id', $this->item->id);
        $this->assertNotSame(DutyJudge::OK, $d['state'], 'التزامُ الشركة الجديدة «سليم» بإيصال الأولى');
    }

    /** أهلُ الثانية يسحبون الدليلَ الذي صار على سجلّهم: ماذا يبقى للأولى؟ */
    public function test_the_new_company_cannot_undo_what_the_former_filed(): void
    {
        $f = $this->filed();
        $theirs = $this->toSister();
        $this->assertTrue($this->row()['done']);
        $this->actingAs($theirs);
        try {
            Proof::withdraw($theirs, 'compliance', $this->item->fresh(), (string) $f->receipt_id);
        } catch (\Throwable) {
        }
        $this->assertTrue($this->row()['done'], 'صار «سقط إيصالُه» عند الأولى، ولا بابَ لها إلى بديل: ' . json_encode($this->row()['needs']));
    }

    // ── الخاصّ ──

    /** خانةُ «ليس فيه خاصّ» لم تُعلَّم: الوصفُ محجوب. والورقةُ التي كُتب عنها؟ */
    public function test_the_paper_of_a_veiled_filing_is_not_open_to_who_does_not_see_the_private(): void
    {
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);
        $f = $this->opened();
        $plain = $this->filer(['v' => 1]);
        $this->assertSame(FilingBook::VEILED, $this->row($plain)['summary']);
        $this->assertNotSame(200, $this->actingAs($plain)->get(route('att.dl', $f->paper_id))->getStatusCode(), 'الوصفُ محجوبٌ والورقةُ تُفتح');
    }

    public function test_the_tick_is_taken_only_as_ticked_and_falls_with_the_next_edit(): void
    {
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);
        $this->actingAs($this->clerk);
        $f = $this->opened(['nothing_private' => '1']);
        $this->assertFalse($f->said_private);
        foreach ([null, '0', 'on', ['1']] as $x) $this->assertTrue(FilingDesk::write($this->clerk, $f->fresh(), $this->said(['nothing_private' => $x]))->said_private, json_encode($x));
    }

    /** ومن فقد رؤيةَ الخاصّ بعد أن كتب لا يقرأ ما كتبه، ولا يرفع الحجبَ بتعديل حقلٍ واحد */
    public function test_editing_one_field_does_not_open_the_others(): void
    {
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);
        $f = $this->opened(['said_by' => 'سرٌّ أوّل', 'said_where' => 'سرٌّ ثانٍ', 'summary' => 'سرٌّ ثالث']);
        $plain = $this->filer();
        $this->actingAs($plain);
        foreach (['said_by', 'said_where', 'summary'] as $k) {
            FilingDesk::write($plain, $f->fresh(), [$k => 'مكتوبٌ جديد', 'basis' => 'person']);
            $r = json_encode($this->row($plain), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('سرٌّ', (string) $r, $k);
            if ($k !== 'summary') $this->assertTrue($f->fresh()->said_private, $k);
        }
    }

    // ── الأبواب ──

    /** ما اعتُمد يتغيّر سجلُّه من أيِّ باب: الردُّ عند التسجيل واحد. وما قُدّم يبقى كما قُدّم */
    public function test_every_door_that_edits_an_approved_record_voids_the_decision_alike(): void
    {
        $f = $this->decidedOn();
        $all = ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1];
        $hand = $this->person(self::READ, null, ['matrix' => ['compliance' => $all]]);
        $said = [];
        $reset = fn () => ComplianceItem::findOrFail($this->item->id)->update(['title' => 'إقرارٌ تجريبيّ', 'due' => '2027-04-15']);
        $fields = fn () => ['title' => 'إقرارٌ آخر', 'kind' => 'ضريبة', 'authority' => 'جهةٌ تجريبية', 'companyId' => (string) $this->co->id, 'status' => 'مطلوب إجراء', 'due' => '2027-04-15', 'version' => ComplianceItem::findOrFail($this->item->id)->version];
        $doors = [
            'web' => fn () => $this->actingAs($hand)->put(route('m.update', ['compliance', $this->item->id]), $fields()),
            'api' => fn () => $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiToken($hand)])->putJson('/api/v1/compliance/' . $this->item->id, $fields()),
        ];
        foreach ($doors as $name => $go) {
            $this->assertLessThan(400, $go()->getStatusCode(), $name);
            $this->assertSame('إقرارٌ آخر', ComplianceItem::findOrFail($this->item->id)->title, $name);
            $this->flushHeaders()->actingAs($this->clerk);
            $said[$name] = $this->refusal(fn () => FilingDesk::record($this->clerk, $f->fresh(), $this->pdf('إيصال.pdf', 'إيصال'), ['filed_on' => '2027-03-10']))['do'][0];
            $reset();
        }
        $this->assertCount(1, array_unique($said));
        $this->assertSame('approved', $f->fresh()->state);
    }

    /** حذفُ السجلّ بعد تقديمه: أيختفي ما قُدّم من سجلِّ الشركة؟ يُسأل من كلِّ باب */
    public function test_deleting_a_record_with_a_filing_is_answered_alike_and_the_filing_is_not_lost(): void
    {
        $this->filed();
        $hand = $this->person(self::READ, null, ['matrix' => ['compliance' => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1]]]);
        $got = [];
        $this->actingAs($hand)->delete(route('m.destroy', ['compliance', $this->item->id]));
        $got['web'] = ComplianceItem::find($this->item->id) === null;
        ComplianceItem::withTrashed()->findOrFail($this->item->id)->restore();
        $this->withHeaders(['Authorization' => 'Bearer ' . $this->apiToken($hand)])->deleteJson('/api/v1/compliance/' . $this->item->id);
        $got['api'] = ComplianceItem::find($this->item->id) === null;
        $this->flushHeaders();
        $this->assertCount(1, array_unique($got), json_encode($got));
        $this->assertCount(1, FilingBook::forReader($this->clerk, (string) $this->co->id), 'حُذف السجلُّ فاختفى ما قُدّم عنه: ' . json_encode($got));
    }

    // ── الأيام والجزاء ──

    public function test_leap_day_and_month_ends(): void
    {
        $this->travelTo('2028-02-29 09:00');
        $this->item->fresh()->update(['due' => '2028-02-29', 'every_months' => 12]);
        $f = $this->decidedOn(FilingDesk::send($this->clerk, $this->opened(['from' => '2028-02-01', 'to' => '2028-02-29'])));
        $this->assertArrayHasKey('next_due', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->pdf('إ.pdf', 'إ'), ['filed_on' => '2028-02-29', 'next_due' => '2029-02-29'])));
        $this->assertArrayHasKey('filed_on', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->pdf('إ.pdf', 'إ'), ['filed_on' => '2028-03-01'])));
        $f = FilingDesk::record($this->clerk, $f, $this->pdf('إ.pdf', 'إ'), ['filed_on' => '2028-02-29', 'next_due' => '2029-02-28']);
        $this->assertSame(['2028-02-29', '2028-02-29', '2029-02-28'], [$f->fresh()->filed_on->toDateString(), $f->fresh()->due_was->toDateString(), $this->item->fresh()->due->toDateString()]);
        $this->assertTrue($this->row()['done']);
        $this->travelTo('2028-03-31 23:50');
        $this->assertSame('2028-03-31', $this->opened(['from' => '2028-03-01', 'to' => '2028-03-31'])->period_to->toDateString());
    }

    public function test_a_rule_that_ends_on_a_leap_day_holds_that_day_and_not_the_next(): void
    {
        $v = (new LawRuleVersion)->forceFill(['state' => 'active', 'in_force_from' => '2027-08-31', 'in_force_to' => '2028-02-29']);
        $this->assertSame([false, true, true, false], array_map(fn ($d) => $v->isInForce($d), ['2027-08-30', '2027-08-31', '2028-02-29', '2028-03-01']));
    }

    public function test_a_penalty_figure_is_held_to_its_quote(): void
    {
        $q = 'يُعاقب بغرامةٍ لا تجاوز 1,000 دينار إن تأخّر شهراً عن 29 فبراير';
        foreach (['غرامة 1000 بعد شهر', 'غرامة 1,000', 'قبل 29 فبراير'] as $ok) $this->assertTrue(PageWords::figuresHold($ok, $q), $ok);
        foreach (['غرامة 100', 'غرامة 10000', 'خلال شهرين', 'خلال 30 يوماً', 'قبل 28 فبراير', 'غرامة ألف دينار'] as $no) $this->assertFalse(PageWords::figuresHold($no, $q), $no);
    }
}
