<?php

namespace App\Support\Sources\Odoo;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * سجلُّ أودو ⇒ صفُّ المرآة. لا يقرأ شبكةً ولا قاعدة: ما يلزمه من شركاتٍ وآباءٍ يُمرَّر إليه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Sync/Mappers/{Partner,Product,SalesOrder,SalesOrderLine,Invoice,InvoiceLine}Mapper.php
 */
final class MirrorMapper
{
    public const VERSION = 1;

    /** @var array<int, array{id: string, currency: ?string}> */
    public array $companies = [];

    /** @var array<int, array{id: string, company: string, currency: string}> آباءُ البنود بمعرّف أودو */
    public array $parents = [];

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
                'category_name' => OdooValue::string($r['categ_id'] ?? null),
                'active' => (bool) ($r['active'] ?? true),
            ],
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
        ];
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

        return ['order_id' => $parent['id'], 'order_odoo_id' => OdooValue::id($r['order_id']),
            'quantity' => OdooValue::decimal($r['product_uom_qty'] ?? null) ?? throw new RowRejected('bad_amount')]
            + $this->line($r, $parent, ['price_subtotal', 'price_tax', 'price_total']);
    }

    private function invoiceLine(array $r): array
    {
        $parent = $this->parent($r['move_id'] ?? null);

        return ['invoice_id' => $parent['id'], 'move_odoo_id' => OdooValue::id($r['move_id']),
            'quantity' => OdooValue::decimal($r['quantity'] ?? null) ?? throw new RowRejected('bad_amount')]
            + $this->line($r, $parent, ['price_subtotal', 'price_total']);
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
