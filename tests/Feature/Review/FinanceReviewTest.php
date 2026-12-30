<?php

namespace Tests\Feature\Review;

use App\Models\Company;
use App\Models\FinDocument;
use App\Support\Finance\Currency;
use App\Support\Workforce\PayrollMonth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class FinanceReviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-08-15 09:00:00');
        $this->actingAs($this->owner);
    }

    private function doc(array $with): FinDocument
    {
        return FinDocument::create($with + ['doc_no' => 'D-' . Str::random(6), 'kind' => 'فاتورة مبيعات', 'total' => 100, 'state' => 'معتمدة', 'date' => now()->toDateString()]);
    }

    private function rate(string $f, string $t, float $r, string $on): void
    {
        DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => $f, 'to_cur' => $t, 'rate' => $r, 'as_of' => $on, 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
    }

    /** Old unpaid dollars without a rate are added to dinars and the screen gives no warning: its label looks at recent documents only. */
    public function test_ceo_unpaid_in_dollars_is_not_called_dinars(): void
    {
        $this->rate('درهم', 'د.ك', 0.08, '2020-01-01');
        $this->doc(['total' => 5000, 'currency' => 'دولار', 'state' => 'متأخرة', 'date' => '2025-06-01', 'due' => '2025-07-01']);
        $this->doc(['total' => 100, 'currency' => 'د.ك', 'date' => '2026-08-02']);
        $r = $this->get(route('ceo'))->assertOk();
        $this->assertTrue($r->viewData('kpi')['unpaid'] !== 5000.0 || $r->viewData('money')['mixed'], json_encode([$r->viewData('kpi')['unpaid'], $r->viewData('currency'), $r->viewData('money')], JSON_UNESCAPED_UNICODE));
    }

    public function test_performance_does_not_call_dollars_dinars(): void
    {
        $this->doc(['total' => 1000, 'currency' => 'دولار']);
        $r = $this->get(route('performance'))->assertOk();
        $this->assertFalse($r->viewData('company')['rev'] === 1000.0 && $r->viewData('currency') === 'د.ك');
    }

    /** Months glued to the word before them were understood before this change; now the duplicate guard no longer sees them. */
    public function test_month_names_understood_before_still_are(): void
    {
        $this->assertSame(['2026-08-01', '2026-08-01', '2026-08-01'], [PayrollMonth::key('شهرأغسطس 2026'), PayrollMonth::key('payrollAug 2026'), PayrollMonth::key('رواتب_أغسطس 2026')]);
    }

    /** Two wrongly keyed runs that must move along a chain: the first is refused by the second, which then moves. */
    public function test_payroll_months_chain(): void
    {
        $co = Company::create(['name_ar' => 'ش']);
        DB::table('payroll_runs')->insert([
            ['id' => '00000000-0000-0000-0000-000000000001', 'name' => 'أ', 'month' => 'حساب أيلول 2026', 'month_key' => '2026-08-01', 'company_id' => $co->id, 'created_at' => now(), 'updated_at' => now()],
            ['id' => '00000000-0000-0000-0000-000000000002', 'name' => 'ب', 'month' => 'أكتوبر 2026', 'month_key' => '2026-09-01', 'company_id' => $co->id, 'created_at' => now(), 'updated_at' => now()]]);
        $this->artisan('hub:payroll-months');
        $this->assertSame(['2026-09-01', '2026-10-01'], DB::table('payroll_runs')->orderBy('id')->pluck('month_key')->map(fn ($v) => substr((string) $v, 0, 10))->all());
    }
}
