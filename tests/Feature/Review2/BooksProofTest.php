<?php

namespace Tests\Feature\Review2;

use App\Support\Ai\Ask\Tools\BooksDebtTool;
use App\Support\Ai\Ask\Tools\BooksProfitTool;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;

/** عيوبٌ في دفاتر الشركة أثبتتها المراجعةُ المستقلة: كلُّ اختبارٍ هنا يسقط على الكود كما وصل، والأرقامُ محسوبةٌ على الورق */
class BooksProofTest extends BooksCase
{
    private function books(): Books
    {
        return Books::for($this->owner, $this->co->id);
    }

    private function journal(int $id, string $type): void
    {
        DB::table('odoo_journals')->insert(['id' => (string) \Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'odoo_id' => $id, 'name' => $type, 'type' => $type]);
    }

    private function watch(): array
    {
        CompanyFeatures::set($this->owner, BooksWatch::FEATURE, $this->co->id, true, 'تجربة');

        return BooksWatch::check($this->co->id);
    }

    /** مارس ٣٠٠٠ − رواتب ١٠٠٠ يوم ٣١ = ٢٠٠٠، وأبريل مثلُه = ٢٠٠٠. فالفرقُ صفر، لا −١٠٠٠ */
    public function test_a_whole_month_is_compared_with_the_whole_month_before_it(): void
    {
        $this->chart();
        $this->entry('2026-01-02', [[10, '1', '0'], [30, '0', '1']]);
        foreach (['2026-03-10' => '2026-03-31', '2026-04-10' => '2026-04-30'] as $sale => $payday) {
            $this->entry($sale, [[10, '3000', '0'], [40, '0', '3000']]);
            $this->entry($payday, [[60, '1000', '0'], [10, '0', '1000']]);
        }
        $s = Statements::profit($this->books(), DateRange::of('2026-04-01', '2026-04-30', 'month'));
        $this->assertSame(['2000.000', '2000.000', '0.000'], [$s['figures']['net'], $s['figures']['previous']['net'], $s['figures']['delta']], json_encode($s['comparison']));
    }

    /** عميلٌ عليه ١٠٠٠ متأخّرة ٩٠ يوماً، وآخرُ له دفعةٌ قديمةٌ ١٠٠٠ لم تُطابَق: دَينُ الأوّل لا يسقط بدفعة الثاني */
    public function test_one_customers_unmatched_credit_does_not_hide_anothers_debt_from_the_watch(): void
    {
        $this->chart();
        $this->entry('2026-01-02', [[10, '5000', '0'], [30, '0', '5000']]);
        $this->entry('2026-02-01', [[12, '1000', '0', ['due_day' => '2026-03-01', 'partner_odoo_id' => 7]], [40, '0', '1000']]);
        $this->assertSame('raised', $this->watch()['overdue']);
        $this->entry('2026-02-10', [[10, '1000', '0'], [12, '0', '1000', ['partner_odoo_id' => 8]]]);
        $this->assertSame('updated', $this->watch()['overdue'], 'أُغلق التنبيهُ ودَينُ العميل ٧ باقٍ كما هو');
    }

    /** فاتورةٌ لم تستحقّ بعد، ودفعةٌ مقدّمةٌ من عميلٍ آخر: لا متأخّرَ هنا، والمتأخّرُ لا يكون سالباً */
    public function test_an_advance_payment_is_not_overdue(): void
    {
        $this->chart();
        $this->partner(7, 'عميلُ الفاتورة');
        $this->partner(8, 'صاحبُ الدفعة المقدّمة');
        $this->entry('2026-01-02', [[10, '1', '0'], [30, '0', '1']]);
        $this->entry('2026-05-20', [[12, '100', '0', ['due_day' => '2026-08-01', 'partner_odoo_id' => 7]], [40, '0', '100']]);
        $this->entry('2026-03-01', [[10, '40', '0'], [12, '0', '40', ['partner_odoo_id' => 8]]]);
        $s = Aging::summary($this->books(), 'receivable', '2026-06-14');
        $this->assertSame(['60.000', '-40.000'], [$s['total'], $s['unapplied']]);
        $v = array_column(app(BooksDebtTool::class)->run($this->owner, ['day' => '2026-06-14'])->measured, 'value', 'label');
        $this->assertSame('0.000', $s['overdue'], 'المتأخّر');
        $this->assertSame('0.000', $v['المستحقُّ لنا — المتأخّر']);
    }

    /** تكلفةٌ في مايو ولا تكلفةَ في يونيو بعد: مجملُ يونيو مجهولٌ لا يساوي إيرادَه */
    public function test_gross_profit_stays_unknown_when_only_the_other_period_has_cost(): void
    {
        $this->chart();
        $this->entry('2026-01-02', [[10, '1', '0'], [30, '0', '1']]);
        $this->entry('2026-05-05', [[10, '900', '0'], [40, '0', '900']]);
        $this->entry('2026-05-06', [[50, '600', '0'], [21, '0', '600']]);
        $this->entry('2026-06-05', [[10, '1000', '0'], [40, '0', '1000']]);
        $s = Statements::profit($this->books(), DateRange::of('2026-06-01', '2026-06-14', 'month'));
        $this->assertSame('1000.000', $s['figures']['income']);
        $this->assertNull($s['figures']['gross'], 'مجملٌ يساوي الإيراد');
    }

    /** ٢٠٢٥: ربحٌ ٥٠٠ أُقفل بقيدٍ إلى الأرباح المحتجزة آخرَ السنة. الميزانيةُ لا تكرّره، أمّا قائمةُ السنة فتقول صفراً بلا كلمة */
    public function test_a_manual_year_end_closing_entry_is_said_beside_the_profit(): void
    {
        $this->chart();
        $this->account(31, '3100', 'أرباح محتجزة', 'equity_retained');
        $this->entry('2025-01-01', [[10, '1000', '0'], [30, '0', '1000']]);
        $this->entry('2025-07-01', [[10, '800', '0'], [40, '0', '800']]);
        $this->entry('2025-08-01', [[60, '300', '0'], [10, '0', '300']]);
        $this->entry('2025-12-31', [[40, '800', '0'], [60, '0', '300'], [31, '0', '500']], ['move_name' => 'CLOSE/2025']);
        $f = Statements::balance($this->books(), '2025-12-31')['figures'];
        $this->assertSame(['1500.000', '1500.000', '0.000'], [$f['assets'], $f['equity'], $f['result_of_year']], 'لا تكرار في الميزانية');
        $s = Statements::profit($this->books(), DateRange::of('2025-01-01', '2025-12-31', 'year'));
        $this->assertTrue($s['figures']['net'] === '500.000' || $s['gaps'] !== [] || $s['notes'] !== [], 'الربح ' . $s['figures']['net'] . ' بلا تنبيهٍ إلى قيد الإقفال');
    }

    /** ما لم يكتمل أوّلُ استيراده مجهول: القائمةُ تقول ذلك، والسطورُ خلفها لا تجمع ما وصل كأنه الرقم */
    public function test_ledger_lines_do_not_total_a_book_whose_first_import_never_finished(): void
    {
        $this->story();
        DB::table('odoo_sync_cursors')->where('entity', 'ledger@' . $this->src->odoo_id)->update(['first_completed_at' => null, 'complete_through_utc' => null]);
        $b = $this->books();
        $this->assertSame(Unavailable::NEVER_SYNCED, Statements::balance($b, '2026-05-31')['state']);
        $html = $this->actingAs($this->owner)->get(route('companybooks.lines', ['company' => $this->co->id, 'section' => 'income', 'to' => '2026-05-31']))->getContent();
        $this->assertFalse(str_contains($html, '1,700.250') && ! str_contains($html, 'استيراد'), 'مجموعٌ جزئيٌّ بلا كلمةٍ عن نقصه');
    }

    /** ‏`banks.balance` حقلٌ حسّاسٌ لا يُرى إلا بمفتاحه (`hub_field_sec`)، ورصيدُ البنك نفسُه هنا بلا ذلك المفتاح */
    public function test_bank_balances_follow_the_sensitive_field_of_the_banks_module(): void
    {
        $this->story();
        $u = $this->reader([$this->co->id], $this->booksMatrix(false));
        $this->assertSame([false, 'hide'], [hub_can($u, 'banks', 'v'), hub_field_mode($u, 'banks', 'balance')]);
        $html = $this->actingAs($u)->get(route('companybooks.index', ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']))->assertOk()->getContent();
        $this->assertFalse(str_contains($html, '1,850.000'), 'ظهر رصيدُ البنك لمن لا يرى وحدةَ البنوك');
    }

    /** ‏`hr.salary` حقلٌ حسّاس، وسطرُ الراتب باسم صاحبه يُقرأ بإذن رؤية العملاء */
    public function test_a_salary_line_does_not_name_its_employee_to_who_cannot_see_salaries(): void
    {
        $this->chart();
        $this->partner(77, 'موظّفٌ بعينه');
        $this->account(61, '6100', 'رواتب', 'expense');
        $this->entry('2026-05-31', [[61, '1234', '0', ['partner_odoo_id' => 77]], [10, '0', '1234']]);
        $u = $this->reader([$this->co->id], $this->booksMatrix());
        $this->assertSame('hide', hub_field_mode($u, 'hr', 'salary'));
        $this->assertStringNotContainsString('موظّفٌ بعينه', json_encode(LedgerEvidence::page(Books::for($u, $this->co->id), ['account' => $this->src->id . ':61', 'to' => '2026-05-31'])['rows']->items(), JSON_UNESCAPED_UNICODE));
    }

    /** حسابُ البنك المعلَّق في أودو لا يُطابَق أبداً (يُستبدل سطرُه عند التسوية)، فشرطُ «فيه ما طوبق» يستثنيه هو */
    public function test_the_bank_suspense_account_itself_is_watched(): void
    {
        $this->chart();
        $this->account(17, '1017', 'Bank Suspense Account', 'asset_current');
        $this->journal(5, 'bank');
        $this->entry('2026-03-01', [[10, '750', '0'], [17, '0', '750']], ['journal_odoo_id' => 5, 'move_type' => 'entry']);
        $this->assertNotSame('fine', $this->watch()['suspense'], 'قبضٌ في البنك منذ ١٠٥ أيامٍ بلا مطابقة، والراصدُ يقول «سليم»');
    }

    /** إيداعٌ وصل ولم يُحفظ: الرصيدُ ناقصٌ معلومُ النقص، فلا يُنبَّه بأنه سالب */
    public function test_held_rows_leave_negative_cash_unknown_as_they_do_for_balance(): void
    {
        $this->chart();
        $this->entry('2026-05-02', [[60, '100', '0'], [10, '0', '100']]);
        DB::table('odoo_sync_rejects')->insert(['id' => (string) \Str::uuid(), 'connection_id' => $this->src->connection_id, 'entity' => 'ledger', 'odoo_id' => 1, 'odoo_company_id' => $this->src->id, 'code' => 'write', 'last_tried_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->watch();
        $this->assertSame(['unknown', 'unknown'], [$r['unbalanced'], $r['cash_negative']]);
    }

    /** فترةٌ أطولُ من الحدّ ومعها اسمُ الشركة: كان الجوابُ أرقامَ الشهر الجاري بلا كلمة */
    public function test_the_profit_tool_refuses_a_period_it_cannot_read_even_when_the_company_is_named(): void
    {
        $this->story();
        $tool = app(BooksProfitTool::class);
        $args = ['from' => '2020-01-01', 'to' => '2026-05-31'];
        $this->assertNotNull($tool->check($args));
        $named = $args + ['company' => $this->co->name_ar];
        if ($tool->check($named) !== null) {
            $this->addToAssertionCount(1);

            return;
        }
        $m = $tool->run($this->owner, $named)->measured;
        $this->assertTrue($m === [], 'سُئل عن 2020-01-01..2026-05-31 فأُجيب عن ' . json_encode($m[0]->period ?? null));
    }

    /** جوابٌ محفوظٌ في يونيو عن «الشهر الماضي» (مايو): رابطُ مصدره في أغسطس يفتح يوليو */
    public function test_the_source_link_of_a_saved_profit_answer_keeps_its_period(): void
    {
        $this->story();
        $m = app(BooksProfitTool::class)->run($this->owner, ['period' => 'last_month'])->measured;
        $this->assertSame(['450.150', '2026-05-01'], [$m[0]->value, $m[0]->period['from']]);
        $this->actingAs($this->owner)->get($m[0]->source)->assertSee('450.150');
        $this->travelTo('2026-08-15 10:00:00');
        $this->booksOn(throughUtc: '2026-08-15 06:00:00');
        $this->assertTrue(str_contains($this->get($m[0]->source)->getContent(), '450.150'), 'الرابطُ يفتح فترةً غيرَ فترة الجواب');
    }

    /** من له عندنا مالٌ لا يُقال عنه «لم يستحقّ بعد» */
    public function test_a_customer_with_a_credit_balance_is_not_called_not_yet_due(): void
    {
        $this->chart();
        $this->partner(8, 'صاحبُ الدفعة المقدّمة');
        $this->entry('2026-03-01', [[10, '40', '0'], [12, '0', '40', ['partner_odoo_id' => 8]]]);
        $html = $this->actingAs($this->owner)->get(route('companybooks.index', ['company' => $this->co->id]))->assertOk()->assertSee('صاحبُ الدفعة المقدّمة')->getContent();
        $this->assertFalse(str_contains($html, 'لم يستحقّ بعد'), 'رصيدُه −40 لصالحه');
    }
}
