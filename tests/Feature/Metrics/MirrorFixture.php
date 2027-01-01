<?php

namespace Tests\Feature\Metrics;

use App\Models\Company;
use App\Models\Mirror\OdooCompany;
use App\Models\OdooConnection;
use App\Models\Role;
use App\Models\User;
use App\Support\Finance\Currency;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesQuestion;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** مرآةٌ صغيرةٌ مصنوعةٌ باليد — كلُّ رقمٍ متوقَّعٍ في الاختبارات يُحسب منها على الورق */
trait MirrorFixture
{
    protected Company $co;

    protected OdooCompany $src;

    private int $seq = 9000;

    protected function bootMirror(): void
    {
        Currency::flush();   // أسعارُ اختبارٍ سابقٍ في الذاكرة
        $this->seedCore();
        $this->co = $this->company('شركة ألف');
        $this->src = $this->source($this->co, 'KWD');
        $this->synced($this->src);
    }

    protected function company(string $name, bool $on = true): Company
    {
        $c = Company::create(['name_ar' => $name]);
        if ($on) CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $c->id, true, 'تجربة');

        return $c;
    }

    protected function source(Company $c, ?string $currency, int $odooId = 1, ?string $connection = null): OdooCompany
    {
        $connection ??= OdooConnection::create(['name' => 'حساب ' . Str::random(4), 'url' => 'https://odoo.example.test', 'db' => 'x', 'username' => 'r@example.test'])->id;

        return OdooCompany::create(['connection_id' => $connection, 'odoo_id' => $odooId, 'name' => 'مصدر ' . $c->name_ar, 'currency_code' => $currency, 'company_id' => $c->id]);
    }

    /** اكتمل استيرادُه حتى اللحظة، ومعه الأطراف. و`$firstDay` أوّلُ مستندٍ فيه، قديمٌ خارجَ كلِّ فترةٍ مسؤولٍ عنها */
    protected function synced(OdooCompany $s, string $throughUtc = '2026-12-31 20:59:59', ?string $firstDay = '2020-01-01'): void
    {
        foreach (['orders', 'order_lines', 'invoices', 'invoice_lines', 'products', 'partners'] as $e) {
            $row = ['complete_through_utc' => $throughUtc, 'first_completed_at' => '2026-01-01 00:00:00', 'updated_at' => now()];
            // `update` يُعيد صفراً على MySQL حين لا تتغيّر القيم: فالوجودُ يُسأل صراحةً
            $at = DB::table('odoo_sync_cursors')->where(['connection_id' => $s->connection_id, 'entity' => $e]);
            $at->exists() ? $at->update($row) : DB::table('odoo_sync_cursors')->insert($row + ['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'entity' => $e, 'created_at' => now()]);
        }
        foreach (['odoo_sales_orders' => 'order_day', 'odoo_invoices' => 'invoice_day'] as $t => $col) DB::table($t)->where('odoo_company_id', $s->id)->where('name', 'أوّلُ مستند')->delete();
        if ($firstDay === null) return;
        $this->order($firstDay, [], ['name' => 'أوّلُ مستند', 'odoo_id' => 1], $s);
        $this->invoice($firstDay, '0', [], ['name' => 'أوّلُ مستند', 'odoo_id' => 1], $s);
    }

    /** @param array<int, array{0: ?int, 1: string}|array{0: ?int, 1: string, 2: array<string, mixed>}> $lines [منتج، مبلغ، زيادات] */
    protected function order(string $day, array $lines, array $x = [], ?OdooCompany $s = null): string
    {
        $s ??= $this->src;
        $id = (string) Str::uuid();
        DB::table('odoo_sales_orders')->insert($x + ['id' => $id, 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $n = $this->seq++,
            'name' => "SO{$n}", 'state' => 'sale', 'order_day' => $day, 'currency_code' => 'KWD', 'partner_odoo_id' => 7]);
        foreach ($lines as $l) DB::table('odoo_sales_order_lines')->insert(($l[2] ?? []) + ['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $this->seq++,
            'order_id' => $id, 'order_odoo_id' => $n, 'product_odoo_id' => $l[0], 'price_subtotal' => $l[1], 'currency_code' => $x['currency_code'] ?? 'KWD']);

        return $id;
    }

    protected function invoice(string $day, string $untaxed, array $lines, array $x = [], ?OdooCompany $s = null): string
    {
        $s ??= $this->src;
        $id = (string) Str::uuid();
        DB::table('odoo_invoices')->insert($x + ['id' => $id, 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $n = $this->seq++,
            'name' => "INV{$n}", 'move_type' => 'out_invoice', 'state' => 'posted', 'invoice_day' => $day, 'currency_code' => 'KWD', 'amount_untaxed' => $untaxed, 'partner_odoo_id' => 7]);
        foreach ($lines as $l) DB::table('odoo_invoice_lines')->insert(($l[2] ?? []) + ['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $this->seq++,
            'invoice_id' => $id, 'move_odoo_id' => $n, 'product_odoo_id' => $l[0], 'price_subtotal' => $l[1], 'currency_code' => $x['currency_code'] ?? 'KWD']);

        return $id;
    }

    protected function product(int $id, string $name, ?OdooCompany $s = null): void
    {
        DB::table('odoo_products')->insert(['id' => (string) Str::uuid(), 'connection_id' => ($s ?? $this->src)->connection_id, 'odoo_id' => $id, 'name' => $name]);
    }

    protected function rate(string $from, string $to, string $rate, string $day): void
    {
        DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => $from, 'to_cur' => $to, 'rate' => $rate, 'as_of' => $day, 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
    }

    /** @return array<string, array<string, int>> أدنى ما يُقرأ به الدفتر، ومعه أسماءُ الأطراف، ورصيدُ البنوك (`$cash`) لمن له مفتاحُه */
    protected static function booksMatrix(bool $names = true, bool $cash = false): array
    {
        return ['fin' => ['v' => 1], 'entries' => ['v' => 1], 'accounts2' => ['v' => 1]] + ($names ? ['clients' => ['v' => 1]] : []) + ($cash ? ['banks' => ['v' => 1, 'fieldsec' => 1]] : []);
    }

    /** الدفترُ مفعَّلٌ للشركة ومستوردٌ حتى اللحظة */
    protected function booksOn(?Company $c = null, ?OdooCompany $s = null, string $throughUtc = '2026-12-31 20:59:59'): void
    {
        CompanyFeatures::set($this->owner, MirrorScope::AREAS['books']['feature'], ($c ?? $this->co)->id, true, 'تجربة');
        foreach (['accounts', 'journals', 'taxes', 'ledger', 'reconciles', 'payments'] as $e) {
            $key = ['connection_id' => ($s ?? $this->src)->connection_id, 'entity' => $e . '@' . ($s ?? $this->src)->odoo_id];   // مؤشّرٌ لكلِّ شركة
            DB::table('odoo_sync_cursors')->where($key)->delete();
            DB::table('odoo_sync_cursors')->insert($key + ['id' => (string) Str::uuid(), 'complete_through_utc' => $throughUtc, 'first_completed_at' => '2026-01-01 00:00:00', 'transform_version' => \App\Support\Sources\Odoo\ReadModels::version($e), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    protected function account(int $id, string $code, string $name, ?string $kind, ?OdooCompany $s = null): int
    {
        $s ??= $this->src;
        DB::table('odoo_accounts')->insert(['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $id, 'code' => $code, 'name' => $name, 'kind' => $kind]);

        return $id;
    }

    /**
     * قيدٌ بسطوره: [حساب، مدين، دائن، زيادات]. لا يُفحص توازنُه: الاختلالُ مقصودٌ أحياناً.
     *
     * @param  list<array{0: ?int, 1: string, 2: string, 3?: array<string, mixed>}>  $lines
     * @return list<int> أرقامُ السطور
     */
    protected function entry(string $day, array $lines, array $x = [], ?OdooCompany $s = null): array
    {
        $s ??= $this->src;
        $move = $x['move_odoo_id'] ?? $this->seq++;
        $ids = [];
        foreach ($lines as $l) {
            $row = ($l[3] ?? []) + $x + ['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $this->seq++, 'move_odoo_id' => $move, 'move_name' => "MOV{$move}",
                'move_type' => 'entry', 'state' => 'posted', 'account_odoo_id' => $l[0], 'entry_day' => $day, 'currency_code' => 'KWD', 'debit' => $l[1], 'credit' => $l[2]];
            DB::table('odoo_ledger_lines')->insert($row);
            $ids[] = (int) $row['odoo_id'];
        }

        return $ids;
    }

    protected function reconcile(int $debitLine, int $creditLine, string $amount, ?string $day, array $x = [], ?OdooCompany $s = null): void
    {
        $s ??= $this->src;
        DB::table('odoo_reconciles')->insert($x + ['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $this->seq++,
            'debit_line_odoo_id' => $debitLine, 'credit_line_odoo_id' => $creditLine, 'amount' => $amount, 'day' => $day]);
    }

    protected function payment(string $day, string $amount, array $x = [], ?OdooCompany $s = null): void
    {
        $s ??= $this->src;
        DB::table('odoo_payments')->insert($x + ['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $n = $this->seq++, 'name' => "PAY{$n}",
            'direction' => 'inbound', 'party' => 'customer', 'partner_odoo_id' => 7, 'state' => 'paid', 'internal_transfer' => false, 'paid_day' => $day, 'currency_code' => 'KWD', 'amount' => $amount]);
    }

    protected function partner(int $id, string $name, ?OdooCompany $s = null): void
    {
        DB::table('odoo_partners')->insert(['id' => (string) Str::uuid(), 'connection_id' => ($s ?? $this->src)->connection_id, 'odoo_id' => $id, 'name' => $name]);
    }

    protected function reader(array $companies = [], array $matrix = ['fin' => ['v' => 1]], array $role = []): User
    {
        $r = Role::create($role + ['name' => 'دور ' . Str::random(6), 'scope' => 'all', 'flags' => [], 'matrix' => $matrix]);

        return User::create(['name' => 'قارئ', 'email' => Str::random(8) . '@example.test', 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now(), 'companies' => $companies]);
    }

    protected function q(string $from, string $to, ?string $by = null, string $metric = MetricRegistry::CONFIRMED, string $cmp = 'previous', int $limit = 10, ?Company $c = null): SalesQuestion
    {
        return new SalesQuestion($metric, ($c ?? $this->co)->id, $from, $to, $cmp, $by, $limit);
    }

    /** صفوفُ المجموعات بأسمائها: الاسمُ ⇒ [الآن، قبل، الفرق، الحصّة، أين] */
    protected static function rows(array $answer): array
    {
        $out = [];
        foreach ($answer['groups'] as $g) $out[$g['label']] = [$g['current'], $g['previous'], $g['delta'], $g['share'], $g['present_in']];

        return $out;
    }

    /** الصفوفُ تساوي الرقمَ دائماً */
    protected function assertAddsUp(array $a): void
    {
        foreach (['current', 'previous', 'delta'] as $k) {
            $sum = \Brick\Math\BigDecimal::zero();
            foreach ($a['groups'] as $g) $sum = $sum->plus($g[$k]);
            $this->assertTrue($sum->isEqualTo($a[$k]), "مجموعُ الصفوف في {$k}: {$sum} والرقمُ {$a[$k]}");
        }
    }

    // ── التجارة: العملاء والمخزون والمشتريات والاشتراكات ──

    protected function customer(int $id, string $name, ?int $commercial = null, ?OdooCompany $s = null): void
    {
        DB::table('odoo_partners')->insert(['id' => (string) Str::uuid(), 'connection_id' => ($s ?? $this->src)->connection_id, 'odoo_id' => $id, 'name' => $name, 'commercial_odoo_id' => $commercial]);
    }

    /** القدرةُ مفعَّلةٌ واكتمل استيرادُ المخزون والمشتريات حتى اللحظة. ومؤشّرُ المجال لكلِّ شركة: `stock@1` */
    protected function supplied(?OdooCompany $s = null, string $throughUtc = '2026-12-31 20:59:59', array $entities = ['stock', 'purchases', 'purchase_lines']): void
    {
        $s ??= $this->src;
        CompanyFeatures::set($this->owner, 'sources.odoo_supply', (string) $s->company_id, true, 'تجربة');
        foreach ($entities as $e) {
            $e .= '@' . $s->odoo_id;
            DB::table('odoo_sync_cursors')->where(['connection_id' => $s->connection_id, 'entity' => $e])->delete();
            DB::table('odoo_sync_cursors')->insert(['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'entity' => $e, 'complete_through_utc' => $throughUtc,
                'first_completed_at' => '2026-01-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** صنفٌ له رفّ، و`$stockable = false` خدمة، و`null` لم يقل المصدر */
    protected function item(int $id, string $name, ?bool $stockable = true, ?OdooCompany $s = null): void
    {
        $this->product($id, $name, $s);
        DB::table('odoo_products')->where(['connection_id' => ($s ?? $this->src)->connection_id, 'odoo_id' => $id])->update(['stockable' => $stockable]);
    }

    protected function stock(int $product, string $quantity, ?string $reserved = '0', int $location = 8, ?OdooCompany $s = null): void
    {
        $s ??= $this->src;
        DB::table('odoo_stock_levels')->insert(['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_id' => $this->seq++, 'odoo_company_id' => $s->id,
            'product_odoo_id' => $product, 'location_odoo_id' => $location, 'location_name' => "رفّ {$location}", 'quantity' => $quantity, 'reserved' => $reserved]);
    }

    /** @param array<int, array{0: ?int, 1: string, 2: ?string}> $lines [منتج، كميّة، ما وصل] */
    protected function purchase(string $day, ?string $planned, array $lines, array $x = [], ?OdooCompany $s = null): string
    {
        $s ??= $this->src;
        $id = (string) Str::uuid();
        DB::table('odoo_purchase_orders')->insert($x + ['id' => $id, 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $n = $this->seq++,
            'name' => "PO{$n}", 'state' => 'purchase', 'order_day' => $day, 'planned_day' => $planned, 'currency_code' => 'KWD', 'partner_odoo_id' => 501]);
        foreach ($lines as $l) DB::table('odoo_purchase_order_lines')->insert(['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $this->seq++,
            'purchase_id' => $id, 'purchase_odoo_id' => $n, 'product_odoo_id' => $l[0], 'quantity' => $l[1], 'received' => $l[2], 'planned_day' => $planned, 'price_subtotal' => '0', 'currency_code' => 'KWD']);

        return $id;
    }

    protected function subscription(?string $monthly, array $x = [], ?OdooCompany $s = null): string
    {
        return $this->order($x['order_day'] ?? '2026-02-01', [], $x + ['is_subscription' => true, 'subscription_state' => '3_progress', 'recurring_monthly' => $monthly], $s);
    }

    /** النموذجُ غيرُ مثبّتٍ في المصدر، كما يكتبه الاستيراد */
    protected function absent(array $entities, ?OdooCompany $s = null): void
    {
        $s ??= $this->src;
        foreach ($entities as $e) DB::table('odoo_sync_cursors')->where(['connection_id' => $s->connection_id, 'entity' => $e . '@' . $s->odoo_id])
            ->update(['absent_at' => now(), 'first_completed_at' => null, 'complete_through_utc' => null]);
    }
}
