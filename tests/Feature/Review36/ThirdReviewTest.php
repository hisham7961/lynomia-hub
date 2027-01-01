<?php

namespace Tests\Feature\Review36;

use App\Models\Attachment;
use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\EvidenceLink;
use App\Models\LegalEntityCompany;
use App\Models\User;
use App\Support\Insights\ActivityFeed;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Support\Law\EntityScope;
use App\Support\Platform\Audit;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Law\FilingFixture;
use Tests\TestCase;

/** المراجعةُ الثالثة للدفعة ٣٦: لمن أوراقُ التقديم وأيُغلق بابٌ على أهله */
class ThirdReviewTest extends TestCase
{
    use FilingFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
    }

    private function row(User $u): array
    {
        return FilingBook::forReader($u, (string) $this->co->id)[0];
    }

    private function code(User $u, string $att): int
    {
        return $this->actingAs($u)->get(route('att.dl', $att))->getStatusCode();
    }

    private function toSister(): User
    {
        foreach ([FilingBook::FEATURE, DutyBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->sister->id, true, 'تجربة');
        $this->linked($this->entity(['name_ar' => 'كيانُ الشقيقة', 'registration_no' => '99']), $this->sister);
        $this->item->fresh()->update(['company_id' => $this->sister->id]);

        return $this->filer(['v' => 1, 'e' => 1, 'attach' => 1, 'd' => 1], only: [(string) $this->sister->id]);
    }

    private function back(): void
    {
        $this->item->fresh()->update(['company_id' => $this->co->id]);
    }

    private function seers(): void
    {
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);
        $this->boss = $this->filer(['v' => 1, 'approve' => 1], self::READ + ['lawPrivate' => 1]);
    }

    public function test_away_and_back_gives_each_company_its_own(): void
    {
        $f = $this->filed();
        $receipt = (string) EvidenceLink::findOrFail($f->receipt_id)->source_id;
        $mine = $this->filer(only: [(string) $this->co->id]);
        $theirs = $this->toSister();
        $this->actingAs($theirs);
        $g = FilingDesk::open($theirs, $this->item->id, $this->said(), $this->pdf('ب.pdf', 'ورقةُ الثانية'));
        $this->assertSame([200, 200, 404], [$this->code($mine, $f->paper_id), $this->code($mine, $receipt), $this->code($mine, $g->paper_id)]);
        $this->back();
        $this->assertSame([200, 200], [$this->code($mine, $f->paper_id), $this->code($mine, $receipt)]);
        $this->assertNotSame(200, $this->code($mine, $g->paper_id));
        $this->assertSame([200, false, true], [$this->code($theirs, $g->paper_id), $this->row($mine)['moved'], $this->row($mine)['done']]);
        // والأولى تفتح غيرَه ولا يسدّها مفتوحُ الثانية، والثانيةُ تتركه
        $this->actingAs($mine);
        $this->assertSame('draft', FilingDesk::open($mine, $this->item->id, $this->said(['from' => '2027-03-01', 'to' => '2027-03-31']), $this->pdf('ج.pdf', 'ج'))->state);
        $this->actingAs($theirs);
        $this->assertSame('dropped', FilingDesk::drop($theirs, $g->fresh(), 'عاد السجلُّ إلى الأولى')->state);
    }

    public function test_lists_activity_audit_search_and_export_do_not_name_the_papers_of_another_company(): void
    {
        $this->actingAs($this->clerk);
        $f = FilingDesk::open($this->clerk, $this->item->id, $this->said(), $this->pdf('ورقةٌ-نادرة.pdf'));
        $f = $this->decidedOn(FilingDesk::send($this->clerk, $f));
        FilingDesk::record($this->clerk, $f, $this->pdf('إيصالٌ-نادر.pdf', 'إيصال'), ['filed_on' => '2027-03-10']);
        $this->toSister();
        $theirs = $this->person(self::READ, [(string) $this->sister->id], ['matrix' => ['compliance' => ['v' => 1, 'e' => 1, 'd' => 1]], 'flags' => ['audit' => 1, 'exp' => 1]]);
        $this->actingAs($theirs);
        $said = ['نشاط' => ActivityFeed::query($theirs)->get()->toJson(JSON_UNESCAPED_UNICODE), 'تدقيق' => Audit::scopedQuery($theirs)->get()->toJson(JSON_UNESCAPED_UNICODE),
            'بحث' => $this->getJson('/search?q=' . urlencode('نادر'))->getContent(), 'قائمة' => $this->get(route('m.index', 'compliance'))->getContent(),
            'تصدير' => (string) $this->get(route('m.export', 'compliance'))->streamedContent(), 'صفحة التدقيق' => $this->get(route('audit.index'))->assertOk()->getContent()];
        $plain = fn ($x) => (string) preg_replace_callback('/\\\\u([0-9a-f]{4})/i', fn ($m) => mb_chr((int) hexdec($m[1])), (string) $x);
        foreach ($said as $where => $x) foreach (['ورقةٌ-نادرة', 'إيصالٌ-نادر', 'تقديمُ الفترة'] as $no) $this->assertFalse(str_contains($plain($x), $no), "$where: $no");
        $this->assertStringContainsString('تقديمُ الفترة', $plain(Audit::scopedQuery($this->owner)->get()->toJson()));
    }

    /** اسمٌ شائع: قيدُ ورقةِ الثانية يغيب عن أهلها لأنّ للأولى ورقةً باسمه */
    public function test_a_common_file_name_does_not_hide_the_new_companys_own_entry(): void
    {
        $this->opened();   // إقرار.pdf
        $theirs = $this->toSister();
        $this->actingAs($theirs);
        $this->post(route('att.store'), ['module' => 'compliance', 'record_id' => $this->item->id, 'files' => [$this->pdf('إقرار.pdf', 'ورقتُنا نحن')]]);
        $mine = Attachment::where('uploaded_by', $theirs->id)->sole();
        $this->assertSame(200, $this->code($theirs, $mine->id));
        $this->actingAs($theirs)->delete(route('att.destroy', $mine->id));
        $this->assertNull(Attachment::find($mine->id));
        $of = DB::table('audits')->where('user_id', $theirs->id)->where('name', 'إقرار.pdf')->count();
        $this->assertGreaterThan(0, $of);
        $this->assertSame($of, \App\Support\Documents\Privilege::audits(DB::table('audits'), $theirs)->where('audits.user_id', $theirs->id)->where('audits.name', 'إقرار.pdf')->count(), 'غاب عنهم قيدُ ما رفعوه هم');
    }

    /** مالكٌ وكاتبٌ يريان الخاصَّ، وأُطفئ الملفُّ القانونيُّ للشركة: ما حالُ إيصالِ ما قُدّم؟ */
    public function test_switching_the_legal_file_off_does_not_shut_the_receipt_on_the_owner(): void
    {
        $this->seers();
        $f = $this->filed();
        $receipt = (string) EvidenceLink::findOrFail($f->receipt_id)->source_id;
        $this->assertSame([200, 200], [$this->code($this->owner, $receipt), $this->code($this->clerk, $receipt)]);
        CompanyFeatures::set($this->owner, EntityScope::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->assertSame(200, $this->code($this->owner, $receipt), 'أُغلق على المالك إيصالُ ما قُدّم للجهة');
    }

    public function test_an_entity_that_left_the_company_does_not_shut_what_was_filed_on_everyone(): void
    {
        $this->seers();
        $f = $this->filed();
        LegalEntityCompany::where('company_id', $this->co->id)->update(['state' => 'ended']);
        $this->assertSame(200, $this->code($this->owner, $f->paper_id));
    }

    /** اعتُمد ثم أُطفئت القدرة: لا يُحذف السجلُّ، ولا بابَ لتركه */
    public function test_with_filings_off_an_approved_one_does_not_lock_its_record(): void
    {
        $f = $this->decidedOn();
        CompanyFeatures::set($this->owner, FilingBook::FEATURE, (string) $this->co->id, false, 'تجربة');
        $this->confirmed($this->owner)->post(route('compliance.filing', $this->item->id), ['do' => 'drop', 'filing' => $f->id, 'why' => 'لا حاجةَ إليه']);
        $this->actingAs($this->owner)->delete(route('m.destroy', ['compliance', $this->item->id]));
        $this->assertTrue(ComplianceItem::find($this->item->id) === null, 'لا يُحذف ولا يُترك، والرسالةُ تدلّ على لوحٍ لا يظهر');
    }

    /** الضابط: والقدرةُ مفعَّلةٌ يُترك ثم يُحذف */
    public function test_with_filings_on_an_approved_one_is_left_then_deleted(): void
    {
        $f = $this->decidedOn();
        $this->confirmed($this->owner)->post(route('compliance.filing', $this->item->id), ['do' => 'drop', 'filing' => $f->id, 'why' => 'لا حاجةَ إليه']);
        $this->actingAs($this->owner)->delete(route('m.destroy', ['compliance', $this->item->id]));
        $this->assertTrue(ComplianceItem::find($this->item->id) === null);
    }

    public function test_a_trashed_company_keeps_its_papers_open_to_the_owner(): void
    {
        $f = $this->filed();
        $this->co->delete();
        $this->assertSame(200, $this->code($this->owner, $f->paper_id));
    }

    public function test_one_refused_in_a_batch_does_not_stop_the_rest_and_trash_comes_back_whole(): void
    {
        $f = $this->filed();
        $free = $this->duty(['title' => 'حرّ']);
        $this->actingAs($this->owner)->post(route('m.bulk', 'compliance'), ['ids' => [$this->item->id, $free->id], 'do' => 'delete', 'action' => 'delete']);
        $this->assertSame([true, false], [ComplianceItem::find($this->item->id) !== null, ComplianceItem::find($free->id) !== null]);
        $this->item = $free;
        $free->restore();
        $g = $this->opened();
        $this->item->fresh()->delete();
        $this->assertSame(200, $this->code($this->clerk, $g->paper_id));
        $this->actingAs($this->owner)->post(route('m.restore', ['compliance', $free->id]));
        $this->actingAs($this->clerk);
        $this->assertSame('waiting', FilingDesk::send($this->clerk, $g->fresh())->state);
        $this->assertSame(200, $this->code($this->clerk, $g->paper_id));
    }

    /** سجلٌّ صار للثانية: تحذفه هي، ويبقى للأولى ما قدّمته */
    public function test_the_new_company_may_delete_its_record_and_the_former_keeps_its_filing(): void
    {
        $f = $this->filed();
        $mine = $this->filer(only: [(string) $this->co->id]);
        $theirs = $this->toSister();
        $this->actingAs($theirs)->delete(route('m.destroy', ['compliance', $this->item->id]));
        $this->assertNull(ComplianceItem::find($this->item->id));
        $this->assertSame([true, 200], [$this->row($mine)['done'], $this->code($mine, $f->paper_id)]);
        $this->assertSame(1, ComplianceFiling::count());
        $thrown = null;
        try {
            ComplianceItem::withTrashed()->findOrFail($this->item->id)->forceDelete();
        } catch (\Throwable $x) {
            $thrown = $x;
        }
        $this->assertNotNull($thrown);
    }

    /** الصورةُ المصغّرةُ بابٌ إلى الورقة نفسِها */
    public function test_the_thumbnail_path_is_as_shut_as_the_paper(): void
    {
        $f = $this->opened();
        \Illuminate\Support\Facades\Storage::disk('local')->put('hub/att/thumb36.jpg', 'x');
        Attachment::whereKey($f->paper_id)->update(['thumb_path' => 'hub/att/thumb36.jpg']);
        $theirs = $this->toSister();
        $this->assertNotSame(200, $this->actingAs($theirs)->get('/files/hub/att/thumb36.jpg')->getStatusCode());
    }
}
