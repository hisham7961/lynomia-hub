<?php

namespace Tests\Feature\Law;

use App\Models\ComplianceFiling;
use App\Models\ComplianceItem;
use App\Models\EvidenceLink;
use App\Models\LawRuleVersion;
use App\Models\User;
use App\Support\Ai\Ask\Tools\Legal\LawFilingsTool;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Filings\FilingActions;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Support\Insights\Duties\Proof;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** بعد المراجعة ٣٦: ما اعتُمد هو ما يُقدَّم، والتقديمُ لشركته، والبيانُ الخاصُّ لا يُقال، وإيصالٌ واحدٌ لالتزامين يقوله إنسان */
class FilingStandsTest extends TestCase
{
    use FilingFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
    }

    /** @return array<string, mixed> */
    private function row(?User $u = null, bool $model = false): array
    {
        return FilingBook::forReader($u ?? $this->clerk, (string) $this->co->id, $model)[0];
    }

    private function record(ComplianceFiling $f, array $in = []): ComplianceFiling
    {
        return FilingDesk::record($this->clerk, $f, $this->pdf('إيصال.pdf', 'إيصالُ الجهة'), $in + ['filed_on' => '2027-03-10']);
    }

    private function onRule(string $kind = 'filing'): LawRuleVersion
    {
        $this->coverage();
        $v = $this->passed($this->ready(['outcome' => ['form' => 'إقرارٌ', 'authority' => 'جهةٌ']], $kind));
        $this->fact($this->firm, 'employee_count', ['count' => '9']);

        return $v;
    }

    private function onPrivate(): LawRuleVersion
    {
        $this->coverage();
        $v = $this->passed($this->ready(['title' => 'إقرارُ من بلغ رأسُ ماله الحدَّ', 'outcome' => ['form' => 'إقرار', 'authority' => 'جهة'], 'expression' => ['test' => ['input' => 'capital.issued', 'of' => 'one', 'op' => '>=', 'values' => ['1000'], 'unit' => 'KWD']]], 'filing', '2000', '10'));
        $this->fact($this->firm, 'share_capital', ['amount' => '771234', 'currency' => 'KWD'], '2027-01-01');
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);

        return $v;
    }

    /** أيُّ شيءٍ ممّا قرأه من قرّر تغيّر بعده: لا يُسجَّل، ويُقال، ويعود بقرارٍ جديد */
    public function test_every_field_that_was_decided_needs_a_new_decision_when_it_changes(): void
    {
        $f = $this->decidedOn();
        $this->assertSame(FilingBook::FILE_IT, $this->row()['needs']);
        foreach (['title' => 'إقرارٌ غيرُه', 'kind' => 'ترخيص تجاري', 'authority' => 'جهةٌ أخرى', 'ref_no' => 'R-9', 'due' => '2027-04-20', 'source' => 'قرارٌ آخر', 'req' => 'أوراقٌ أخرى', 'fee' => '12.50'] as $k => $new) {
            $was = $this->item->fresh()->getAttribute($k);
            $this->item->fresh()->update([$k => $new]);
            $this->assertStringContainsString('تغيّر', (string) $this->row()['needs'], $k);
            $this->assertStringContainsString('تغيّر', $this->refusal(fn () => $this->record($f))['do'][0], $k);
            $this->item->fresh()->update([$k => $was]);
        }
        $this->firm->fresh()->update(['registration_no' => '777']);
        $this->assertArrayHasKey('do', $this->refusal(fn () => $this->record($f)));
        // يُعاد ويُعتمد كما صار، ثم يُسجَّل
        FilingDesk::giveBack($this->clerk, $f, 'تغيّر رقمُ السجل');
        $f = $this->decidedOn(FilingDesk::send($this->clerk, $f->fresh()));
        $this->assertSame('filed', $this->record($f)->state);
    }

    public function test_what_was_filed_is_told_as_it_was_filed(): void
    {
        $this->filed();
        $this->item->fresh()->update(['title' => 'إقرارُ السنة القادمة', 'authority' => 'جهةٌ أخرى']);
        $this->assertSame(['إقرارٌ تجريبيّ', 'جهةٌ تجريبية', '2027-04-15'], [$this->row()['title'], $this->row()['authority'], $this->row()['due']]);
    }

    /** لم تُسحب القاعدة: تغيّر ما في الملفّ فلم تعد تنطبق، أو طُلب النظرُ فيها */
    public function test_a_rule_that_no_longer_applies_or_waits_for_review_stops_the_filing(): void
    {
        $v = $this->onRule();
        $f = $this->decidedOn(FilingDesk::send($this->clerk, $this->opened(['basis' => 'rule', 'version' => $v->id])));
        $v->fresh()->forceFill(['review_at' => now(), 'review_why' => 'تغيّر مصدرُها'])->save();
        $this->assertArrayHasKey('do', $this->refusal(fn () => $this->record($f)));
        $v->fresh()->forceFill(['review_at' => null, 'review_why' => null])->save();
        $this->assertSame(FilingBook::FILE_IT, $this->row()['needs']);
        DB::table('legal_entity_facts')->where('fact_key', 'employee_count')->delete();
        $this->assertStringContainsString('سقط ما بُني عليه', (string) $this->row()['needs']);
        $this->assertArrayHasKey('do', $this->refusal(fn () => $this->record($f)));
        $this->assertSame(0, EvidenceLink::count(), 'ولا إيصالَ يبقى لما رُدّ');
        // ولا بابَ له في الصفحة
        $this->actingAs($this->clerk)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee('قدّمتُه، أسجّل إيصالَه')->assertSee('أعده إلى الإعداد');
    }

    private function toSister(): void
    {
        foreach ([FilingBook::FEATURE, DutyBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->sister->id, true, 'تجربة');
        $this->linked($this->entity(['name_ar' => 'كيانُ الشقيقة', 'registration_no' => '99']), $this->sister);
        $this->moveTo($this->sister);
    }

    public function test_a_moved_record_leaves_its_filings_with_their_company_and_the_open_one_is_left_there(): void
    {
        $f = $this->decidedOn();
        $this->toSister();
        $theirs = $this->filer(only: [(string) $this->sister->id]);
        $this->assertSame([], FilingBook::forReader($theirs, (string) $this->sister->id));
        $r = $this->row();
        $this->assertSame([true, 'إقرارٌ تجريبيّ'], [$r['moved'], $r['title']]);
        $this->assertStringContainsString('نُقل السجلُّ', (string) $r['needs']);
        // ما كتبته الشركةُ الثانية في السجلّ لا يُقال للأولى
        $this->actingAs($this->owner);
        $this->item->fresh()->update(['title' => 'عنوانُ الشقيقة']);
        $this->assertSame('إقرارٌ تجريبيّ', $this->row()['title']);
        $this->assertSame([], FilingActions::mine($this->clerk, [$r], (string) $this->co->id));
        // لا يفعل فيه أحدٌ إلا تركَه، ولا يتركه أهلُ الثانية
        $go = fn (User $u, string $do) => $this->confirmed($u)->post(route('compliance.filing', $this->item->id), ['do' => $do, 'filing' => $f->id, 'why' => 'نُقل السجلّ']);
        foreach (['return', 'send', 'write', 'answer'] as $do) $go($this->clerk, $do)->assertNotFound();
        $go($theirs, 'drop')->assertNotFound();
        $go($this->filer(['v' => 1]), 'drop')->assertNotFound();
        $this->confirmed($this->clerk)->get(route('compliance.board', ['company' => $this->co->id, 'tab' => 'filings']))->assertOk()->assertSee('اتركه')->assertDontSee(route('m.show', ['compliance', $this->item->id]));
        $go($this->clerk, 'drop')->assertRedirect(route('compliance.board', ['tab' => 'filings']));
        $this->assertSame(['dropped', null], [$f->fresh()->state, $f->fresh()->open_key]);
        $this->assertDatabaseHas('audits', ['action' => FilingDesk::AUDIT, 'record_id' => $this->item->id, 'company_id' => $this->co->id, 'reason' => 'نُقل السجلّ']);
    }

    public function test_who_is_held_to_projects_does_not_learn_of_a_moved_record(): void
    {
        $this->filed();
        $this->toSister();
        $this->assertCount(1, FilingBook::forReader($this->clerk, (string) $this->co->id));
        $this->clerk->role->forceFill(['scope' => 'proj'])->save();
        $this->assertSame([], FilingBook::forReader($this->clerk->fresh(), (string) $this->co->id));
    }

    /** الجملةُ واحدةٌ قامت القاعدةُ أو سقطت، على الشاشة والهاتف وللنموذج */
    public function test_a_private_basis_is_said_the_same_whether_it_stands_or_fell(): void
    {
        $v = $this->onPrivate();
        $f = FilingDesk::send($this->clerk, $this->opened(['basis' => 'rule', 'version' => $v->id]));
        $plain = $this->filer(['v' => 1, 'e' => 1, 'attach' => 1, 'approve' => 1]);
        $say = fn () => json_encode([$this->row($plain)['basis'], $this->row($plain)['needs'], $this->row($this->clerk, true)['basis'], $this->row($this->clerk, true)['needs'], FilingDesk::whyNotApprove($plain, $f->fresh(), $this->item->fresh())], JSON_UNESCAPED_UNICODE);
        $before = $say();
        $this->assertNull($this->row($plain)['basis']['stands']);
        foreach ([$v->title, 'KW-', 'سقط', 'تنطبق', 'رأس'] as $x) $this->assertStringNotContainsString($x, (string) $before);
        $this->actingAs($plain)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee($v->title)->assertSee(FilingBook::PRIVATE);
        $this->assertStringNotContainsString($v->title, $this->words($this->phone($plain)->getJson('/api/mobile/v1/ops/compliance/filings?company=' . $this->co->id)->assertOk()));
        // ومن يراه يقرؤه
        $this->assertStringContainsString($v->title, $this->row()['basis']['says']);
        DB::table('legal_entity_facts')->where('fact_key', 'share_capital')->delete();
        $this->assertSame($before, $say(), 'تغيّر القولُ بتغيّر البيان');
        $this->assertFalse($this->row()['basis']['stands']);
        $this->actingAs($this->second);
        $this->unasked(fn () => RuleDesk::withdraw($this->second, $v->fresh(), 'نُقض مصدرُها'));
        $this->assertSame($before, $say(), 'تغيّر القولُ بسحب القاعدة');
        // ولا يفعل فيه إلا من يراه
        $this->actingAs($plain);
        $this->assertStringContainsString('يلزمه بيانٌ خاصٌّ', (string) FilingBook::unfounded($plain, $f->fresh()));
    }

    /** كلامُ من يرى الخاصَّ قد يحمله */
    public function test_the_words_of_who_sees_the_private_are_kept_from_who_does_not(): void
    {
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);
        $said = ['said_by' => 'المحامي: رأسُ المال 771234', 'said_where' => 'رسالة', 'summary' => 'لأنّ رأسَ المال بلغ الحدّ'];
        $f = FilingDesk::send($this->clerk, $this->opened($said));
        $plain = $this->filer();
        $r = $this->row($plain);
        $this->assertSame([FilingBook::VEILED, FilingBook::VEILED], [$r['basis']['says'], $r['summary']]);
        $page = (string) $this->actingAs($plain)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->getContent();
        $this->assertMaskedValueAbsent('771234', $page);
        $this->assertStringNotContainsString('بلغ الحدّ', $page);
        $this->assertStringContainsString('لا تظهر لحسابك', (string) FilingDesk::whyNotApprove($this->boss, $f, $this->item->fresh()));
        // ولا يمحوه من لا يراه إن ترك مكانَه فارغاً
        $this->actingAs($plain);
        $f = FilingDesk::write($plain, $f, ['basis' => 'person', 'said_by' => '', 'said_where' => '', 'summary' => '']);
        $this->assertSame([$said['said_by'], $said['summary'], true], [$f->said_by, $f->summary, $f->said_private]);
        $f = FilingDesk::write($plain, $f, $this->said());
        $this->assertFalse($f->said_private);
        // والكاتبُ يقول إنّه خالٍ منه
        $this->actingAs($this->clerk);
        FilingDesk::write($this->clerk, $f, $this->said(['nothing_private' => '1']));
        $this->assertStringContainsString('محاسبُ الشركة', $this->row($plain)['basis']['says']);
        // أمّا النموذجُ فلا يصله كلامُ شخص
        $this->actingAs($this->owner);
        $told = (string) json_encode((new LawFilingsTool())->run($this->owner, [])->rows, JSON_UNESCAPED_UNICODE);
        foreach (['محاسبُ الشركة', 'رسالتُه', 'إقرارُ الشهرين'] as $x) $this->assertStringNotContainsString($x, $told);
    }

    public function test_one_receipt_for_two_duties_is_said_by_a_person_and_written_down(): void
    {
        $this->filed();
        $first = $this->item;
        $this->item = $this->duty(['title' => 'إقرارٌ ثانٍ']);
        $f = $this->decidedOn();
        $this->assertArrayHasKey('file', $this->refusal(fn () => $this->record($f)));
        $this->assertStringNotContainsString($first->title . '»', $this->refusal(fn () => $this->record($f))['file'][0]);
        $this->assertSame('filed', $this->record($f, ['shared_why' => 'أعطت الجهةُ إيصالاً واحداً للإقرارين'])->state);
        $this->assertSame('أعطت الجهةُ إيصالاً واحداً للإقرارين', $f->fresh()->shared_why);
        $this->assertDatabaseHas('audits', ['record_id' => $this->item->id, 'reason' => 'أعطت الجهةُ إيصالاً واحداً للإقرارين']);
        $row = collect(FilingBook::forReader($this->clerk, (string) $this->co->id))->firstWhere('id', $f->id);
        $this->assertStringContainsString('لالتزامٍ آخرَ أيضاً', $row['receipt']);
        // والبديلُ كذلك، وما لم يتكرّر لا يُكتب له شيء
        Proof::withdraw($this->clerk, 'compliance', $this->item->fresh(), (string) $f->fresh()->receipt_id);
        $this->assertArrayHasKey('file', $this->refusal(fn () => FilingDesk::replaceReceipt($this->clerk, $f, $this->pdf('إيصال.pdf', 'إيصالُ الجهة'))));
        $this->assertNull(FilingDesk::replaceReceipt($this->clerk, $f, $this->pdf('غيره.pdf', 'إيصالٌ آخر'), ['shared_why' => 'كُتب بلا حاجة'])->shared_why);
        // وشركةٌ أخرى لا يُقال عن أوراقها
        $this->toSister();
        $this->actingAs($this->owner);
        $far = ComplianceItem::create(['title' => 'هناك', 'company_id' => $this->sister->id, 'due' => '2027-04-15']);
        $x = FilingDesk::send($this->owner, FilingDesk::open($this->owner, $far->id, $this->said(), $this->pdf('ب.pdf', 'ب')));
        $x = $this->unasked(fn () => FilingDesk::approve($this->owner, $x, FilingBook::seen($x->fresh(), $far->fresh())));
        $this->assertSame('filed', FilingDesk::record($this->owner, $x, $this->pdf('إيصال.pdf', 'إيصالُ الجهة'), ['filed_on' => '2027-03-10'])->state);
    }

    public function test_a_withdrawn_receipt_stays_withdrawn_after_a_full_restore_and_it_is_said(): void
    {
        $f = $this->filed();
        $this->assertSame(0, Artisan::call('hub:backup'), Artisan::output());
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/stands-' . uniqid() . '.json'));
        Proof::withdraw($this->clerk, 'compliance', $this->item->fresh(), (string) $f->receipt_id);
        try {
            foreach ([[], ['--truncate' => true]] as $with) {
                $code = Artisan::call('hub:import', ['file' => $file] + $with);
                $this->assertStringContainsString('أدلّةٌ سُحبت بعد النسخة', $said = Artisan::output());
                $this->assertSame(0, $code, $said);
                $this->assertNotNull(EvidenceLink::findOrFail($f->receipt_id)->withdrawn_at);
                $this->assertFalse($this->row($this->clerk->fresh())['done']);
            }
        } finally {
            @unlink($file);
        }
    }
}
