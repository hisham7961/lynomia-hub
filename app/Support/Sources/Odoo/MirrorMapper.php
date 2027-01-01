<?php

namespace App\Support\Sources\Odoo;

use App\Support\Fabric\Identity\Plain;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * سجلُّ أودو ⇒ صفُّ المرآة. لا يقرأ شبكةً ولا قاعدة: ما يلزمه من شركاتٍ وآباءٍ يُمرَّر إليه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Sync/Mappers/{Partner,Product,SalesOrder,SalesOrderLine,Invoice,InvoiceLine,
 *        Account,Journal,Payment,Quant,Reconciliation,AccountingEntryLine,PurchaseOrder,PurchaseOrderLine}Mapper.php
 */
final class MirrorMapper
{
    /** @var array<int, array{id: string, currency: ?string}> */
    public array $companies = [];

    /** @var ?array{id: string, currency: ?string} الشركةُ التي تُقرأ لها كياناتُ المجالات */
    public ?array $lane = null;

    /** @var array<int, array{id: string, company: string, currency: string}> آباءُ البنود بمعرّف أودو */
    public array $parents = [];

    /** @var array<int, ?string> القيدُ ⇒ نوعُه، حيث لا يقوله السطر (أودو ١٥) */
    public array $moveTypes = [];

    /** @var array<int, string> سطرُ الدفتر ⇒ يومُه، لتسويةٍ بلا تاريخ */
    public array $lineDays = [];

    /** @return array<string, mixed> @throws RowRejected */
    public function map(string $entity, array $r): array
    {
        return match ($entity) {
            'orders' => $this->order($r),
            'order_lines' => $this->orderLine($r),
            'invoices' => $this->invoice($r),
            'invoice_lines' => $this->invoiceLine($r),
            'products' => [
                'name' => OdooValue::string($r['name'] ?? null) ?? '#' . $r['id'],
                'default_code' => OdooValue::string($r['default_code'] ?? null, 120),
                'barcode' => OdooValue::string($r['barcode'] ?? null, 64),
                'category_name' => OdooValue::string($r['categ_id'] ?? null),
                'active' => (bool) ($r['active'] ?? true),
                'stockable' => self::stockable($r),
                'uom_odoo_id' => OdooValue::id($r['uom_id'] ?? null),
                'uom_name' => OdooValue::string(OdooValue::label($r['uom_id'] ?? null), 120),
            ],
            'uoms' => $this->uom($r),
            'accounts' => $this->account($r),
            'journals' => [
                'odoo_company_id' => $this->own()['id'],
                'name' => OdooValue::string($r['name'] ?? null) ?? '#' . $r['id'],
                'type' => OdooValue::string($r['type'] ?? null, 24) ?? throw new RowRejected('bad_shape'),
                'default_account_odoo_id' => OdooValue::id($r['default_account_id'] ?? null),
                'suspense_account_odoo_id' => OdooValue::id($r['suspense_account_id'] ?? null),
                'currency_code' => OdooValue::currency($r['currency_id'] ?? null),
                'active' => (bool) ($r['active'] ?? true),
            ],
            'taxes' => [
                'odoo_company_id' => $this->own()['id'],
                'name' => OdooValue::string($r['name'] ?? null) ?? '#' . $r['id'],
                'side' => OdooValue::string($r['type_tax_use'] ?? null, 12),
                'shape' => OdooValue::string($r['amount_type'] ?? null, 16),
                'rate' => OdooValue::decimal($r['amount'] ?? null, 4),
                'included' => array_key_exists('price_include', $r) ? (bool) $r['price_include'] : null,
                'group_odoo_id' => OdooValue::id($r['tax_group_id'] ?? null),
                'group_name' => OdooValue::string($r['tax_group_id'] ?? null),
                'active' => (bool) ($r['active'] ?? true),
            ],
            'ledger' => $this->ledgerLine($r),
            'reconciles' => $this->reconcile($r),
            'payments' => $this->payment($r),
            'stock' => [
                'odoo_company_id' => $this->own()['id'],
                'product_odoo_id' => OdooValue::id($r['product_id'] ?? null) ?? throw new RowRejected('bad_shape'),
                'location_odoo_id' => OdooValue::id($r['location_id'] ?? null) ?? throw new RowRejected('bad_shape'),
                'location_name' => OdooValue::string($r['location_id'] ?? null),
                'quantity' => OdooValue::decimal($r['quantity'] ?? null) ?? throw new RowRejected('bad_amount'),
                'reserved' => OdooValue::decimal($r['reserved_quantity'] ?? null),
            ],
            'purchases' => $this->purchase($r),
            'purchase_lines' => $this->purchaseLine($r),
            'partners' => [
                'name' => OdooValue::string($r['name'] ?? null) ?? '#' . $r['id'],
                'country_code' => preg_match('/^[A-Z]{2}$/', (string) OdooValue::string($r['country_code'] ?? null, 9), $m) === 1
                    ? $m[0] : CountryCodes::fromName(OdooValue::label($r['country_id'] ?? null)),
                'commercial_odoo_id' => OdooValue::id($r['commercial_partner_id'] ?? null),
            ],
            default => throw new \InvalidArgumentException($entity),
        } + ['source_write_utc' => self::at($r['write_date'] ?? null)];
    }

    public static function at(mixed $utc): ?string
    {
        return OdooValue::utc($utc)?->format('Y-m-d H:i:s');
    }

    private function order(array $r): array
    {
        [$company, $currency] = $this->place($r);
        $at = OdooValue::utc($r['date_order'] ?? null);
        $state = OdooValue::string($r['state'] ?? null, 24) ?? throw new RowRejected('bad_shape');
        if ($at === null && in_array($state, ['sale', 'done'], true)) throw new RowRejected('no_date');
        $rate = OdooValue::decimal($r['currency_rate'] ?? null, 12);   // من عملة الشركة إلى عملة الأمر

        return [
            'odoo_company_id' => $company['id'],
            'name' => OdooValue::string($r['name'] ?? null, 64) ?? '#' . $r['id'],
            'client_ref' => Plain::reference(OdooValue::string($r['client_order_ref'] ?? null)),
            'partner_odoo_id' => OdooValue::id($r['partner_id'] ?? null),
            'state' => $state,
            'ordered_at_utc' => $at?->format('Y-m-d H:i:s'),
            // يومُ العمل بتوقيت المنشأة: ٢٢:٣٠ بالعالميّ هو اليومُ التالي في الكويت
            'order_day' => $at?->setTimezone((string) config('app.timezone'))->format('Y-m-d'),
            'currency_code' => $currency,
            ...$this->amounts($r, ['amount_untaxed', 'amount_tax', 'amount_total']),
            'rate_to_company' => $currency === $company['currency'] ? '1' : ($rate !== null && BigDecimal::of($rate)->isPositive()
                ? OdooValue::plain(BigDecimal::one()->dividedBy($rate, 12, RoundingMode::HALF_UP)) : null),
            'team_odoo_id' => OdooValue::id($r['team_id'] ?? null),
            'team_name' => OdooValue::string($r['team_id'] ?? null),
            'website_odoo_id' => OdooValue::id($r['website_id'] ?? null),
            'website_name' => OdooValue::string($r['website_id'] ?? null),
            // null = لا يقوله هذا الأودو (لا تطبيقَ اشتراكات)، وfalse = أمرٌ عاديّ
            'is_subscription' => array_key_exists('is_subscription', $r) ? (bool) $r['is_subscription'] : null,
            'subscription_state' => OdooValue::string($r['subscription_state'] ?? null, 24),
            'recurring_monthly' => OdooValue::decimal($r['recurring_monthly'] ?? null),
            'starts_day' => OdooValue::day($r['start_date'] ?? null),
            'ends_day' => OdooValue::day($r['end_date'] ?? null),
            'next_invoice_day' => OdooValue::day($r['next_invoice_date'] ?? null),
        ];
    }

    /** ‏`is_storable` منذ ١٨، وقبلها نوعُ الصنف `product` في `detailed_type` ثم في `type` */
    private static function stockable(array $r): ?bool
    {
        if (array_key_exists('is_storable', $r)) return (bool) $r['is_storable'];
        $type = OdooValue::string($r['detailed_type'] ?? null) ?? OdooValue::string($r['type'] ?? null);

        return $type === null ? null : $type === 'product';
    }

    /** وحدةُ البند، باسم حقلها في هذا الإصدار */
    private static function unit(array $r): ?int
    {
        return OdooValue::id($r['product_uom_id'] ?? null) ?? OdooValue::id($r['product_uom'] ?? null);
    }

    /**
     * حجمُ الوحدة بمرجع فئتها: الدزينةُ ١٢. حتى أودو ١٨ هو `factor_inv` (و`factor` مقلوبُه)، ومنذ ١٩ هو `factor` نفسُه
     * بجذر الشجرة. ولا تُحوَّل وحدةٌ إلى أخرى إلا بفئةٍ أو جذرٍ واحد.
     *
     * الأصل: premier-dash bcbd06372 backend/app/Domain/Sync/Mappers/UomMapper.php
     */
    private function uom(array $r): array
    {
        $of = fn (string $k) => ($d = OdooValue::decimal($r[$k] ?? null, 10)) !== null && BigDecimal::of($d)->isPositive() ? BigDecimal::of($d) : null;
        if (($category = OdooValue::id($r['category_id'] ?? null)) !== null) {
            $family = 'c:' . $category;
            $size = $of('factor_inv') ?? $of('factor')?->toBigRational()->reciprocal()->toScale(10, RoundingMode::HALF_UP);
        } else {
            $root = preg_match('/^(\d+)\//', (string) OdooValue::string($r['parent_path'] ?? null), $m) === 1 ? (int) $m[1]
                : (array_key_exists('relative_uom_id', $r) && OdooValue::id($r['relative_uom_id']) === null ? (int) $r['id'] : null);
            $family = $root === null ? null : 'r:' . $root;
            $size = $family === null ? null : $of('factor');
        }

        return ['name' => OdooValue::string($r['name'] ?? null, 120) ?? '#' . $r['id'], 'family' => $family, 'size' => $size === null ? null : OdooValue::plain($size)];
    }

    private function account(array $r): array
    {
        return [
            'odoo_company_id' => $this->own()['id'],
            // رقمُ الحساب لهذه الشركة: أودو ١٨ يحسبه للشركة الأولى في السياق، ولذلك تُقرأ كلُّ شركةٍ وحدَها
            'code' => OdooValue::string($r['code'] ?? null, 64),
            'name' => OdooValue::string($r['name'] ?? null) ?? '#' . $r['id'],
            'kind' => AccountKind::of($r),
            'reconcile' => array_key_exists('reconcile', $r) ? (bool) $r['reconcile'] : null,   // أيقبل المطابقة؟ وبلا الحقل مجهول
            'active' => array_key_exists('active', $r) ? (bool) $r['active'] : ! ($r['deprecated'] ?? false),
        ];
    }

    private function ledgerLine(array $r): array
    {
        $company = $this->own();
        $move = OdooValue::id($r['move_id'] ?? null) ?? throw new RowRejected('bad_shape');
        $state = OdooValue::string($r['parent_state'] ?? null, 16) ?? throw new RowRejected('bad_shape');
        $day = OdooValue::day($r['date'] ?? null);
        if ($day === null && $state === 'posted') throw new RowRejected('no_date');
        $tax = OdooValue::id($r['tax_line_id'] ?? null);
        $name = OdooValue::string($r['move_name'] ?? null, 64) ?? OdooValue::string($r['move_id'], 64);

        return [
            'odoo_company_id' => $company['id'],
            'move_odoo_id' => $move,
            'move_name' => $name === '/' ? null : $name,
            'move_type' => OdooValue::string($r['move_type'] ?? null, 24) ?? $this->moveTypes[$move] ?? null,
            'state' => $state,
            'account_odoo_id' => OdooValue::id($r['account_id'] ?? null),
            'journal_odoo_id' => OdooValue::id($r['journal_id'] ?? null),
            'partner_odoo_id' => OdooValue::id($r['partner_id'] ?? null),
            'entry_day' => $day,
            'due_day' => OdooValue::day($r['date_maturity'] ?? null),
            'currency_code' => $company['currency'] ?? throw new RowRejected('no_currency'),
            ...$this->amounts($r, ['debit', 'credit']),
            'document_currency' => OdooValue::currency($r['currency_id'] ?? null),
            'document_amount' => OdooValue::decimal($r['amount_currency'] ?? null),
        ] + (hub_has_col('odoo_ledger_lines', 'tax_odoo_id') ? [
            'tax_odoo_id' => $tax,
            'tax_name' => OdooValue::string($r['tax_line_id'] ?? null),
            'tax_group_odoo_id' => OdooValue::id($r['tax_group_id'] ?? null),
            'tax_group_name' => OdooValue::string($r['tax_group_id'] ?? null),
        ] : []) + (hub_has_col('odoo_ledger_lines', 'purchase_line_odoo_id') ? ['purchase_line_odoo_id' => OdooValue::id($r['purchase_line_id'] ?? null)] : [])
            + (hub_has_col('odoo_ledger_lines', 'tax_base') ? ['tax_base' => $tax === null ? null : OdooValue::decimal($r['tax_base_amount'] ?? null), 'tax_share_odoo_id' => OdooValue::id($r['tax_repartition_line_id'] ?? null)] : []);
    }

    private function reconcile(array $r): array
    {
        $debit = OdooValue::id($r['debit_move_id'] ?? null) ?? throw new RowRejected('bad_shape');
        $credit = OdooValue::id($r['credit_move_id'] ?? null) ?? throw new RowRejected('bad_shape');
        // بلا تاريخٍ من أودو: أحدثُ يومَي السطرين. واليومُ الحاليُّ تخمينٌ يُضخّم كلَّ ذمّةٍ ماضية
        $day = OdooValue::day($r['max_date'] ?? null);
        if ($day === null && isset($this->lineDays[$debit], $this->lineDays[$credit])) $day = max($this->lineDays[$debit], $this->lineDays[$credit]);

        return [
            'odoo_company_id' => $this->own()['id'], 'debit_line_odoo_id' => $debit, 'credit_line_odoo_id' => $credit,
            'day' => $day ?? throw new RowRejected('no_date'),
            ...$this->amounts($r, ['amount']),
        ];
    }

    private function payment(array $r): array
    {
        [$company, $currency] = $this->place($r);
        $state = OdooValue::string($r['state'] ?? null, 24) ?? throw new RowRejected('bad_shape');
        $day = OdooValue::day($r['date'] ?? null);
        if ($day === null && $state !== 'draft') throw new RowRejected('no_date');
        $name = OdooValue::string($r['name'] ?? null, 64);

        return [
            'odoo_company_id' => $company['id'],
            'name' => $name === '/' ? null : $name,
            'direction' => OdooValue::string($r['payment_type'] ?? null, 12) ?? throw new RowRejected('bad_shape'),
            'party' => OdooValue::string($r['partner_type'] ?? null, 12),
            'partner_odoo_id' => OdooValue::id($r['partner_id'] ?? null),
            'journal_odoo_id' => OdooValue::id($r['journal_id'] ?? null),
            'move_odoo_id' => OdooValue::id($r['move_id'] ?? null),
            'state' => $state === 'canceled' ? 'cancel' : $state,   // كلمةٌ واحدةٌ لما سمّاه ١٨ اسماً آخر
            'internal_transfer' => self::internalTransfer($r),
            'paid_day' => $day,
            'currency_code' => $currency,
            ...$this->amounts($r, ['amount']),
        ];
    }

    /** غيابُ الحقلين معاً مجهولٌ لا «ليس تحويلاً»: تحويلٌ بين حسابَي الشركة يُعدّ تحصيلاً */
    private static function internalTransfer(array $r): ?bool
    {
        if (array_key_exists('is_internal_transfer', $r)) return (bool) $r['is_internal_transfer'];

        return array_key_exists('paired_internal_transfer_payment_id', $r) ? OdooValue::id($r['paired_internal_transfer_payment_id']) !== null : null;
    }

    private function purchase(array $r): array
    {
        [$company, $currency] = $this->place($r);
        $state = OdooValue::string($r['state'] ?? null, 24) ?? throw new RowRejected('bad_shape');
        $day = self::officeDay($r['date_order'] ?? null);
        if ($day === null && in_array($state, ['purchase', 'done'], true)) throw new RowRejected('no_date');

        return [
            'odoo_company_id' => $company['id'],
            'name' => OdooValue::string($r['name'] ?? null, 64) ?? '#' . $r['id'],
            'partner_odoo_id' => OdooValue::id($r['partner_id'] ?? null),
            'state' => $state, 'order_day' => $day, 'planned_day' => self::officeDay($r['date_planned'] ?? null),
            'currency_code' => $currency,
            ...$this->amounts($r, ['amount_untaxed', 'amount_tax', 'amount_total']),
        ];
    }

    private function purchaseLine(array $r): array
    {
        $parent = $this->parent($r['order_id'] ?? null);

        return [
            'odoo_company_id' => $parent['company'], 'purchase_id' => $parent['id'], 'purchase_odoo_id' => OdooValue::id($r['order_id']),
            'product_odoo_id' => OdooValue::id($r['product_id'] ?? null),
            'name' => OdooValue::string(OdooValue::label($r['product_id'] ?? null), 500),   // لا وصفَ البند: نصٌّ حرّ
            'planned_day' => self::officeDay($r['date_planned'] ?? null),
            'quantity' => OdooValue::decimal($r['product_qty'] ?? null) ?? throw new RowRejected('bad_amount'),
            'received' => OdooValue::decimal($r['qty_received'] ?? null),
            'uom_odoo_id' => self::unit($r),
            'currency_code' => $parent['currency'],
            ...$this->amounts($r, ['price_subtotal']),
        ];
    }

    /** يومُ لحظةٍ عالميّةٍ بتوقيت المنشأة */
    private static function officeDay(mixed $utc): ?string
    {
        return OdooValue::utc($utc)?->setTimezone((string) config('app.timezone'))->format('Y-m-d');
    }

    /** @return array{id: string, currency: ?string} */
    private function own(): array
    {
        return $this->lane ?? throw new RowRejected('no_company');
    }

    private function invoice(array $r): array
    {
        [$company, $currency] = $this->place($r);
        $type = OdooValue::string($r['move_type'] ?? null, 24);
        $state = OdooValue::string($r['state'] ?? null, 16);
        if (! in_array($type, ReadModels::MOVES, true) || $state === null) throw new RowRejected('bad_shape');
        // تاريخُ المستند، والمسودةُ قد لا تحمله
        $day = OdooValue::day($r['invoice_date'] ?? null) ?? OdooValue::day($r['date'] ?? null);
        if ($day === null && $state === 'posted') throw new RowRejected('no_date');
        $name = OdooValue::string($r['name'] ?? null, 64);

        return [
            'odoo_company_id' => $company['id'],
            'name' => $name === '/' ? null : $name,
            'move_type' => $type,
            'state' => $state,
            'payment_state' => OdooValue::string($r['payment_state'] ?? null, 24),
            'partner_odoo_id' => OdooValue::id($r['partner_id'] ?? null),
            'invoice_day' => $day,
            'due_day' => OdooValue::day($r['invoice_date_due'] ?? null),
            'currency_code' => $currency,
            // أودو يكتب المرتجعَ موجباً ويفرّقه `move_type`: يُحفظ كما ورد، والطرحُ عند القراءة
            ...$this->amounts($r, ['amount_untaxed', 'amount_tax', 'amount_total', 'amount_residual']),
            'rate_to_company' => $currency === $company['currency'] ? '1' : $this->postedRate($r),
            'team_odoo_id' => OdooValue::id($r['team_id'] ?? null),
            'team_name' => OdooValue::string($r['team_id'] ?? null),
            'reversed_odoo_id' => OdooValue::id($r['reversed_entry_id'] ?? null),
        ];
    }

    private function orderLine(array $r): array
    {
        $parent = $this->parent($r['order_id'] ?? null);

        return ['order_id' => $parent['id'], 'order_odoo_id' => OdooValue::id($r['order_id']), 'uom_odoo_id' => self::unit($r),
            'quantity' => OdooValue::decimal($r['product_uom_qty'] ?? null) ?? throw new RowRejected('bad_amount')]
            + (hub_has_col('odoo_sales_order_lines', 'unit_cost') ? ['unit_cost' => OdooValue::decimal($r['purchase_price'] ?? null)] : [])
            + $this->line($r, $parent, ['price_subtotal', 'price_tax', 'price_total']);
    }

    private function invoiceLine(array $r): array
    {
        $parent = $this->parent($r['move_id'] ?? null);

        return ['invoice_id' => $parent['id'], 'move_odoo_id' => OdooValue::id($r['move_id']),
            'quantity' => OdooValue::decimal($r['quantity'] ?? null) ?? throw new RowRejected('bad_amount')]
            + (hub_has_col('odoo_invoice_lines', 'sale_line_odoo_ids') ? self::orderLinesOf($r['sale_line_ids'] ?? null) : [])
            + $this->line($r, $parent, ['price_subtotal', 'price_total']);
    }

    /** سطورُ الأمر وراء البند: لم يقلها أودو (null)، أو قال لا شيء ('')، أو أرقامُها @return array{sale_line_odoo_ids: ?string, sale_line_odoo_id: ?int} */
    private static function orderLinesOf(mixed $ids): array
    {
        if (! is_array($ids)) return ['sale_line_odoo_ids' => null, 'sale_line_odoo_id' => null];
        $ids = array_values(array_unique(array_filter($ids, fn ($id) => is_int($id) && $id > 0)));
        sort($ids);

        return ['sale_line_odoo_ids' => implode(',', $ids), 'sale_line_odoo_id' => count($ids) === 1 ? $ids[0] : null];
    }

    private function line(array $r, array $parent, array $amounts): array
    {
        return [
            'odoo_company_id' => $parent['company'],
            'product_odoo_id' => OdooValue::id($r['product_id'] ?? null),
            // اسمُ الصنف لا وصفُ البند: الوصفُ نصٌّ حرٌّ قد يحمل بياناتِ شخص
            'name' => OdooValue::string(OdooValue::label($r['product_id'] ?? null), 500),
            'currency_code' => $parent['currency'],
            'display_type' => ($t = OdooValue::string($r['display_type'] ?? null, 24)) === 'product' ? null : $t,
            ...$this->amounts($r, $amounts),
        ];
    }

    /** سعرُ المستند إلى عملة الشركة كما رحّله أودو نفسُه */
    private function postedRate(array $r): ?string
    {
        foreach (['amount_total', 'amount_untaxed'] as $f) {
            $doc = BigDecimal::of(OdooValue::decimal($r[$f] ?? null) ?? '0')->abs();
            $own = BigDecimal::of(OdooValue::decimal($r[$f . '_signed'] ?? null) ?? '0')->abs();
            if ($doc->isPositive() && $own->isPositive()) return OdooValue::plain($own->dividedBy($doc, 12, RoundingMode::HALF_UP));
        }

        return null;
    }

    /** @return array{0: array{id: string, currency: ?string}, 1: string} */
    private function place(array $r): array
    {
        return [
            $this->companies[OdooValue::id($r['company_id'] ?? null) ?? 0] ?? throw new RowRejected('no_company'),
            OdooValue::currency($r['currency_id'] ?? null) ?? throw new RowRejected('no_currency'),
        ];
    }

    private function parent(mixed $ref): array
    {
        return $this->parents[OdooValue::id($ref) ?? 0] ?? throw new RowRejected('no_parent');
    }

    /** @param list<string> $keys @return array<string, string> */
    private function amounts(array $r, array $keys): array
    {
        $out = [];
        foreach ($keys as $k) $out[$k] = OdooValue::decimal($r[$k] ?? null) ?? throw new RowRejected('bad_amount');

        return $out;
    }
}
