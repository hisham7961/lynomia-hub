<?php

namespace Tests\Feature\Planning;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\Role;
use App\Models\User;
use App\Support\Metrics\Planning\History;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** شركةٌ لها ثلاثُ سنواتٍ من المبيعات والقيود، كلُّ رقمٍ فيها يُحسب على الورق */
abstract class PlanningCase extends TestCase
{
    use MirrorFixture;
    use RefreshDatabase;

    /** اليومُ في الاختبارات: الخميس 10 سبتمبر 2026، وآخرُ يومٍ مكتملٍ أمسِ */
    protected const TODAY = '2026-09-10';

    private const THROUGH = '2026-09-09 20:59:59';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse(self::TODAY . ' 09:00', config('app.timezone')));
        Cache::flush();
        $this->bootMirror();
        $this->synced($this->src, self::THROUGH, '2023-01-01');
        DB::table('odoo_sales_orders')->where('name', 'أوّلُ مستند')->update(['lines_subtotal' => '0']);
        $this->plan();
    }

    protected function plan(?Company $c = null): void
    {
        foreach (['planning.budgets', 'planning.forecast'] as $k) CompanyFeatures::set($this->owner, $k, ($c ?? $this->co)->id, true, 'تجربة');
    }

    /** أمرٌ واحدٌ في منتصف كلِّ شهرٍ حتى أغسطس 2026، وما وقع في سبتمبر يومَ 5 @param list<int|string> $amounts */
    protected function sales(array $amounts, ?string $september = null, ?OdooCompany $s = null, string $currency = 'KWD'): void
    {
        $m = History::shift('2026-09', -count($amounts));
        foreach ($amounts as $a) {
            $this->order($m . '-15', [[null, (string) $a]], ['currency_code' => $currency, 'lines_subtotal' => (string) $a], $s);
            $m = History::shift($m, 1);
        }
        if ($september !== null) $this->order('2026-09-05', [[null, $september]], ['currency_code' => $currency, 'lines_subtotal' => $september], $s);
    }

    /** دليلُ حساباتٍ صغير، والدفترُ مفعَّلٌ حتى أمس */
    protected function chart(?Company $c = null, ?OdooCompany $s = null): void
    {
        $this->booksOn($c, $s, self::THROUGH);
        foreach ([[1, '101', 'البنك', 'asset_cash'], [2, '121', 'العملاء', 'asset_receivable'], [3, '211', 'الموردون', 'liability_payable'], [4, '401', 'المبيعات', 'income'],
            [5, '501', 'تكلفة المبيعات', 'expense_direct_cost'], [6, '601', 'مصروفات', 'expense'], [7, '602', 'الإهلاك', 'expense_depreciation'], [8, '301', 'رأس المال', 'equity'], [9, '231', 'ضريبة', 'liability_current']] as [$id, $code, $name, $kind]) $this->account($id, $code, $name, $kind, $s);
    }

    /** فاتورةُ عميلٍ أو مورّد، ومعها سدادُها إن كان. موجبٌ على العميل */
    protected function bill(string $day, string $due, string $amount, ?string $paid = null, int $partner = 7, bool $supplier = false, ?OdooCompany $s = null): void
    {
        $x = ['partner_odoo_id' => $partner, 'move_type' => $supplier ? 'in_invoice' : 'out_invoice'];
        [$own] = $supplier ? $this->entry($day, [[3, '0', $amount, ['due_day' => $due]], [5, $amount, '0']], $x, $s) : $this->entry($day, [[2, $amount, '0', ['due_day' => $due]], [4, '0', $amount]], $x, $s);
        if ($paid === null) return;
        [$other] = $supplier ? $this->entry($paid, [[3, $amount, '0'], [1, '0', $amount]], ['partner_odoo_id' => $partner], $s) : $this->entry($paid, [[2, '0', $amount], [1, $amount, '0']], ['partner_odoo_id' => $partner], $s);
        $supplier ? $this->reconcile($other, $own, $amount, $paid, [], $s) : $this->reconcile($own, $other, $amount, $paid, [], $s);
    }

    /** كلُّ ما يلزم ليُرى التخطيطُ كاملاً */
    protected static function fullMatrix(): array
    {
        $see = ['v' => 1];

        return self::booksMatrix(true, true) + ['budgets' => $see + ['a' => 1, 'e' => 1], 'payroll' => $see, 'subs' => $see, 'recur' => $see, 'obligations' => $see, 'tasks' => $see + ['a' => 1]];
    }

    protected function planner(?Company $c = null, array $flags = [], ?array $matrix = null): User
    {
        return $this->reader([($c ?? $this->co)->id], $matrix ?? self::fullMatrix(), ['flags' => $flags]);
    }

    protected function payrollRun(string $month, string $payDate, string $total, string $status = 'معتمد', ?Company $c = null, string $currency = 'د.ك'): string
    {
        DB::table('payroll_runs')->insert(['id' => $id = (string) Str::uuid(), 'name' => 'رواتب ' . $month, 'month' => $month, 'month_key' => $month . '-01', 'company_id' => ($c ?? $this->co)->id, 'total' => $total, 'currency' => $currency, 'status' => $status, 'pay_date' => $payDate,
            'version' => 1, 'archived' => false, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    protected function subscriptionRow(string $service, string $renew, ?string $amount, string $cycle = 'شهري', bool $auto = true, ?Company $c = null, string $currency = 'د.ك'): void
    {
        DB::table('subscriptions')->insert(['id' => (string) Str::uuid(), 'service' => $service, 'renew' => $renew, 'amount' => $amount, 'cycle' => $cycle, 'auto_renew' => $auto, 'currency' => $currency, 'status' => 'نشط', 'company_id' => ($c ?? $this->co)->id,
            'version' => 1, 'archived' => false, 'created_at' => now(), 'updated_at' => now()]);
    }
}
