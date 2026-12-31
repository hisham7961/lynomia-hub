<?php

namespace Tests\Feature\Review36;

use App\Models\ComplianceFiling;
use App\Support\Insights\Duties\DutyBook;
use App\Support\Insights\Duties\Filings\FilingBook;
use App\Support\Insights\Duties\Filings\FilingDesk;
use App\Support\Law\Rules\RuleDesk;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Law\FilingFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّة للدفعة ٣٦: التقديمات */
class FilingReviewTest extends TestCase
{
    use FilingFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootFilings();
        Http::preventStrayRequests();
    }

    private function receipt(string $in = 'إيصالُ الجهة')
    {
        return $this->pdf('إيصال.pdf', $in);
    }

    /** يومُ الترقية: الرايةُ الجامعةُ القديمة لا تصير اعتماداً للتقديمات بلا منح */
    public function test_the_old_general_flag_does_not_decide_filings_until_granted(): void
    {
        $old = $this->person(self::READ, null, ['matrix' => ['compliance' => ['v' => 1, 'e' => 1]], 'flags' => ['approve' => 1]]);
        $f = $this->waiting();
        $this->assertFalse(FilingBook::decides($old, $this->item));
        $this->assertNotNull(FilingDesk::whyNotApprove($old, $f, $this->item->fresh()));
        $this->confirmed($old)->get(route('m.show', ['compliance', $this->item->id]))->assertOk()->assertDontSee('أعتمده');
    }

    /** ما اعتُمد «لجهةٍ أ بموعد كذا» لا يُسجَّل وقد صار السجلُّ لجهةٍ ب */
    public function test_changing_the_authority_after_the_decision_voids_it(): void
    {
        $f = $this->decidedOn();
        $this->item->fresh()->update(['authority' => 'جهةٌ أخرى تماماً', 'title' => 'إقرارٌ غيرُه']);
        $this->assertArrayHasKey('do', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->receipt(), ['filed_on' => '2027-03-10'])));
    }

    /** سُحبت القاعدةُ بعد الاعتماد: لا يُقدَّم عليها بصمت */
    public function test_a_rule_withdrawn_after_the_decision_is_not_filed_on_silently(): void
    {
        $this->coverage();
        $v = $this->passed($this->ready(['outcome' => ['form' => 'إقرارٌ', 'authority' => 'جهةٌ']], 'filing'));
        $this->fact($this->firm, 'employee_count', ['count' => '9']);
        $f = $this->decidedOn(FilingDesk::send($this->clerk, $this->opened(['basis' => 'rule', 'version' => $v->id])));
        $this->actingAs($this->second);
        $this->unasked(fn () => RuleDesk::withdraw($this->second, $v->fresh(), 'نُقض مصدرُها'));
        $this->actingAs($this->clerk);
        $this->travel(1)->days();
        $this->assertStringContainsString('سقط ما بُني عليه', (string) FilingBook::forReader($this->clerk, (string) $this->co->id)[0]['needs']);
        $this->assertArrayHasKey('do', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->receipt(), ['filed_on' => '2027-03-11'])));
    }

    /** سجلٌّ نُقل ومعه تقديمٌ مفتوح: لا يُسدّ بابُه في شركته الجديدة بتقديمٍ لا يراه أحد */
    public function test_a_record_moved_with_an_open_filing_is_not_locked_forever(): void
    {
        $this->opened();
        foreach ([FilingBook::FEATURE, DutyBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->sister->id, true, 'تجربة');
        $this->linked($this->entity(['name_ar' => 'كيانُ الشقيقة', 'registration_no' => '99']), $this->sister);
        $this->item->fresh()->update(['company_id' => $this->sister->id]);
        $this->actingAs($this->owner);
        $this->assertSame([], FilingBook::forReader($this->owner, (string) $this->sister->id));
        try {
            $new = FilingDesk::open($this->owner, $this->item->id, $this->said(['from' => '2027-03-01', 'to' => '2027-03-31']), $this->pdf('آ.pdf', 'آ'));
        } catch (\Illuminate\Validation\ValidationException $x) {
            $this->fail('سُدّ البابُ: ' . $x->validator->errors()->first());
        }
        $this->assertSame((string) $this->sister->id, $new->company_id);
    }

    /** والفترةُ التي قُدّم عنها في الشركة الأولى لا تُسمّى لأهل الثانية ولا تسدّها */
    public function test_a_filed_period_of_the_former_company_does_not_block_the_new_one(): void
    {
        $this->filed();
        foreach ([FilingBook::FEATURE, DutyBook::FEATURE] as $k) CompanyFeatures::set($this->owner, $k, (string) $this->sister->id, true, 'تجربة');
        $this->linked($this->entity(['name_ar' => 'كيانُ الشقيقة', 'registration_no' => '99']), $this->sister);
        $this->item->fresh()->update(['company_id' => $this->sister->id]);
        $this->actingAs($this->owner);
        try {
            FilingDesk::open($this->owner, $this->item->id, $this->said(), $this->pdf('آ.pdf', 'آ'));
        } catch (\Illuminate\Validation\ValidationException $x) {
            $this->fail('قيل لأهل الثانية: ' . $x->validator->errors()->first());
        }
        $this->assertSame(2, ComplianceFiling::count());
    }

    public function test_one_receipt_is_not_the_receipt_of_two_periods(): void
    {
        $this->filed();
        $f = FilingDesk::send($this->clerk, $this->opened(['from' => '2027-03-01', 'to' => '2027-03-09']));
        $f = $this->decidedOn($f);
        $this->assertArrayHasKey('file', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->receipt(), ['filed_on' => '2027-03-10'])));
    }

    /** إيصالٌ واحدٌ لالتزامين مختلفين يمرّ بلا كلمة */
    public function test_one_receipt_is_not_silently_the_receipt_of_two_duties(): void
    {
        $this->filed();
        $this->item = $this->duty(['title' => 'إقرارٌ ثانٍ']);
        $f = $this->decidedOn();
        $this->assertArrayHasKey('file', $this->refusal(fn () => FilingDesk::record($this->clerk, $f, $this->receipt(), ['filed_on' => '2027-03-10'])));
    }

    public function test_periods_at_month_and_year_ends(): void
    {
        $this->travelTo('2028-01-02 09:00');
        foreach (['2027-02-29', '2027-13-01', '2027-04-31', '٢٠٢٧-٠١-٠١'] as $bad) $this->assertArrayHasKey('to', $this->refusal(fn () => $this->opened(['from' => '2027-01-01', 'to' => $bad])), $bad);
        $f = $this->decidedOn(FilingDesk::send($this->clerk, $this->opened(['from' => '2027-12-01', 'to' => '2027-12-31'])));
        FilingDesk::record($this->clerk, $f, $this->receipt(), ['filed_on' => '2028-01-02']);
        // الفترةُ التالية تبدأ في اليوم التالي بلا تداخل، واليومُ المشترك تداخل
        $this->assertArrayHasKey('from', $this->refusal(fn () => $this->opened(['from' => '2027-12-31', 'to' => '2028-01-31'])));
        $this->assertSame('2028-02-29', $this->opened(['from' => '2028-01-01', 'to' => '2028-02-29'])->period_to->toDateString());
    }

    /** لا يُترك في الجدول تقديمٌ من شركةٍ أخرى تحت يد من لا يصله، ولا تتغيّر حالٌ بلا إنسان */
    public function test_a_filing_id_of_another_record_is_not_reachable_through_this_one(): void
    {
        $f = $this->waiting();
        $other = $this->duty(['title' => 'آخر']);
        foreach (['approve', 'return', 'drop', 'send', 'write', 'answer'] as $do) $this->confirmed($this->owner)->post(route('compliance.filing', $other->id), ['do' => $do, 'filing' => $f->id, 'why' => 'x', 'seen' => 'x'])->assertNotFound();
        $this->assertSame('waiting', $f->fresh()->state);
        $this->assertSame(1, DB::table('compliance_filings')->count());
    }

    /** من لا يرى رأسَ المال يقرأ في الشاشة والهاتف أنّ قاعدتَه تنطبق */
    public function test_who_does_not_see_the_private_fact_is_not_told_its_verdict_on_the_screen(): void
    {
        $this->coverage();
        $v = $this->passed($this->ready(['title' => 'إقرارُ من بلغ رأسُ ماله الحدَّ', 'outcome' => ['form' => 'إقرار', 'authority' => 'جهة'], 'expression' => ['test' => ['input' => 'capital.issued', 'of' => 'one', 'op' => '>=', 'values' => ['1000'], 'unit' => 'KWD']]], 'filing', '2000', '10'));
        $this->fact($this->firm, 'share_capital', ['amount' => '771234', 'currency' => 'KWD'], '2027-01-01');
        $this->clerk = $this->filer(law: self::READ + ['lawPrivate' => 1]);
        $this->opened(['basis' => 'rule', 'version' => $v->id]);
        $plain = $this->filer(['v' => 1]);
        $this->actingAs($plain)->get(route('law.rules.entity', $this->firm->id))->assertOk()->assertSee(\App\Support\Law\Rules\RuleWords::ANSWERS['hidden']);
        $b = FilingBook::forReader($plain, (string) $this->co->id)[0]['basis'];
        $this->assertFalse($b['stands'] === true && str_contains($b['says'], $v->title), json_encode($b, JSON_UNESCAPED_UNICODE));
    }

    /** نسخةٌ أقدمُ من سحب الإيصال تعيده دليلاً قائماً؟ */
    public function test_restoring_does_not_make_a_withdrawn_receipt_done_again(): void
    {
        $f = $this->filed();
        $this->assertSame(0, \Artisan::call('hub:backup'));
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/rev36-' . uniqid() . '.json'));
        \App\Support\Insights\Duties\Proof::withdraw($this->clerk, 'compliance', $this->item->fresh(), (string) $f->receipt_id);
        $this->assertFalse(FilingBook::forReader($this->clerk, (string) $this->co->id)[0]['done']);
        try {
            $this->assertSame(0, \Artisan::call('hub:import', ['file' => $file]), \Artisan::output());
            $this->assertFalse(FilingBook::forReader($this->clerk->fresh(), (string) $this->co->id)[0]['done'], 'عاد «قُدّم» بإيصالٍ سُحب');
        } finally {
            @unlink($file);
        }
    }

    /** نسخةٌ أخذت قبل التقديم، ثم استعادةٌ كاملة: التقديمُ يبقى «قُدّم» وإيصالُه؟ */
    public function test_a_full_restore_of_an_older_copy_says_the_truth_about_a_filed_one(): void
    {
        $this->decidedOn();
        $this->assertSame(0, \Artisan::call('hub:backup'));
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/rev36-' . uniqid() . '.json'));
        $this->filed(ComplianceFiling::firstOrFail());
        try {
            $this->assertSame(0, \Artisan::call('hub:import', ['file' => $file, '--truncate' => true]), \Artisan::output());
            $r = FilingBook::forReader($this->clerk->fresh(), (string) $this->co->id)[0];
            $this->assertSame('filed', $r['state']);
            if (! $r['done']) $this->assertStringContainsString('سقط إيصالُه', (string) $r['receipt']);
        } finally {
            @unlink($file);
        }
    }
}
