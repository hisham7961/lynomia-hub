<?php

namespace Tests\Feature\Changes;

use App\Support\Insights\Changes\ChangeAnswer;
use App\Support\Insights\Changes\ChangeCatalogue;
use App\Support\Insights\Changes\ChangeScope;
use App\Support\Insights\Changes\PaymentLimit;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Books\BooksCase;

/**
 * شركةٌ تغيّر فيها كلُّ ما يُنظر فيه، وكلُّ رقمٍ فيها يُحسب على الورق. اليومُ 15 يونيو 2026: آخرُ شهرٍ استقرّ مايو،
 * والأشهرُ الثلاثةُ مارسُ إلى مايو مقابل ديسمبر إلى فبراير.
 */
abstract class ChangesCase extends BooksCase
{
    /** تسويقُ مايو 2025 إلى أبريل 2026: وسيطُه 100 */
    protected const MARKETING = ['100', '95', '105', '100', '98', '102', '100', '97', '103', '100', '99', '101'];

    protected function setUp(): void
    {
        parent::setUp();
        CompanyFeatures::set($this->owner, ChangeCatalogue::FEATURE, $this->co->id, true, 'تجربة');
        $this->supplied(throughUtc: '2026-06-15 06:00:00');
    }

    /** اثنا عشر شهراً سواء: إيرادٌ 1000 وتكلفةٌ 400 وإيجارٌ 150. ثم مايو: التكلفةُ 500 والتسويقُ 400، وإهلاكٌ 5000 */
    protected function ledger(): void
    {
        $this->chart();
        $this->account(61, '6100', 'تسويق', 'expense');
        $this->account(70, '7000', 'إهلاك', 'expense_depreciation');
        $this->entry('2025-05-01', [[10, '9000', '0'], [30, '0', '9000']]);
        foreach (self::MARKETING as $i => $v) $this->month(now()->parse('2025-05-01')->addMonthsNoOverflow($i)->format('Y-m'), '1000', '400', $v);
        $this->month('2026-05', '1000', '500', '400');
        $this->entry('2026-05-31', [[70, '5000', '0'], [30, '0', '5000']]);
    }

    protected function month(string $m, string $income, string $cost, string $marketing): void
    {
        $this->entry("{$m}-10", [[10, $income, '0'], [40, '0', $income]]);
        $this->entry("{$m}-12", [[50, $cost, '0'], [10, '0', $cost]]);
        $this->entry("{$m}-20", [[60, '150', '0'], ...($marketing === '0' ? [] : [[61, $marketing, '0']]), [10, '0', (string) (150 + (int) $marketing)]]);
    }

    /** المفوترُ مارس–مايو 1000: للعميل 7 وفرعِه 71 ستّمئةٌ، والصنفُ 1 سبعمئة. وقبلها 500: مئةٌ منها للعميل 7 */
    protected function selling(): void
    {
        foreach ([[7, 'شركة الواحة', null], [71, 'الواحة، فرع الجهراء', 7], [9, 'بيت الضيافة', null]] as [$id, $name, $of]) $this->customer($id, $name, $of);
        $this->product(1, 'مولّد');
        $this->product(2, 'خدمة تركيب');
        $this->invoice('2025-12-10', '100', [[1, '100']]);
        $this->invoice('2026-01-10', '400', [[2, '400']], ['partner_odoo_id' => 9]);
        $this->invoice('2026-03-05', '350', [[1, '350']]);
        $this->invoice('2026-04-05', '250', [[1, '250']], ['partner_odoo_id' => 71]);
        $this->invoice('2026-05-05', '400', [[1, '100'], [2, '300']], ['partner_odoo_id' => 9]);
    }

    /** الصنفُ 1 من المورّد 501: كان بعشرة وصار باثني عشر. ومن المورّد 502 ثابت */
    protected function buying(): void
    {
        $this->customer(501, 'مصنع الشرق');
        $this->customer(502, 'مؤسسة الغرب');
        if (DB::table('odoo_products')->where('odoo_id', 1)->doesntExist()) $this->product(1, 'مولّد');
        $this->bought('2026-01-15', 501, [[1, '10', '100']]);
        $this->bought('2026-02-15', 502, [[1, '10', '110']]);
        $this->bought('2026-03-15', 501, [[1, '20', '240']]);
        $this->bought('2026-05-15', 502, [[1, '10', '110']]);
    }

    /** الدفترُ والمبيعاتُ والمشترياتُ معاً، ودفعةٌ واحدةٌ بلغت الحدّ: ثماني ملاحظات */
    protected function everyChange(): void
    {
        $this->ledger();
        $this->selling();
        $this->buying();
        $this->payment('2026-01-05', '9000');
        $this->payment('2026-06-10', '5000', ['name' => 'PAY-B']);
        PaymentLimit::set($this->owner, $this->co->id, '3000');
    }

    /** أمرُ شراءٍ مؤكّدٌ ببنوده: [صنف، كميّة، المبلغ قبل الضريبة، زيادات] @param list<array{0: ?int, 1: string, 2: string, 3?: array<string, mixed>}> $lines */
    protected function bought(string $day, int $vendor, array $lines, array $x = []): void
    {
        $total = array_reduce($lines, fn ($c, $l) => $c->plus($l[2]), \Brick\Math\BigDecimal::zero());
        $id = $this->purchase($day, $day, [], $x + ['partner_odoo_id' => $vendor, 'amount_untaxed' => (string) $total, 'amount_total' => (string) $total]);
        $n = (int) DB::table('odoo_purchase_orders')->where('id', $id)->value('odoo_id');
        foreach ($lines as $i => $l) DB::table('odoo_purchase_order_lines')->insert(($l[3] ?? []) + ['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'odoo_id' => $n * 100 + $i,
            'purchase_id' => $id, 'purchase_odoo_id' => $n, 'product_odoo_id' => $l[0], 'name' => 'بندٌ ' . $l[0], 'quantity' => $l[1], 'received' => $l[1], 'price_subtotal' => $l[2], 'currency_code' => $x['currency_code'] ?? 'KWD']);
    }

    /** ما يقرأ كلَّ الكواشف */
    protected static function everything(): array
    {
        return self::booksMatrix(true) + ['purchases' => ['v' => 1], 'suppliers' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1]];
    }

    protected function answer(string $what): ChangeAnswer
    {
        return ChangeCatalogue::read($what, ChangeScope::scheduled($this->co->id));
    }

    protected function set(string $key, string $value): void
    {
        \App\Models\Setting::updateOrCreate(['key' => $key], ['value' => $value]);
        \Illuminate\Support\Facades\Cache::forget('settings:all');
    }

    /** الأرقامُ باسمها @return array<string, ?string> */
    protected static function facts(\App\Support\Insights\Changes\Change $c): array
    {
        return array_column($c->facts, 'value', 'label');
    }

    /** @return list<\stdClass> */
    protected function alerts(string $group): array
    {
        return DB::table('alert_instances')->where('domain', ChangeCatalogue::GROUPS[$group]['domain'])->orderBy('id')->get()->all();
    }
}
