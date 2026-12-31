<?php

namespace App\Support\Insights\Books\Audit;

use App\Models\Mirror\OdooCompany;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** دفاترُ شركةٍ ومدّةٌ يُسأل عنها. والملاحظةُ صفٌّ واحدٌ بهويّة شرطها: `condition` وما يعرّف سجلَّه في مصدره */
final readonly class AuditScope
{
    public function __construct(public Books $b, public string $from, public string $to, public string $today)
    {
    }

    /** سطورُ الدفتر المرحّلة في المدّة */
    public function posted(OdooCompany $s): Builder
    {
        return Ledger::posted($s)->where('l.entry_day', '>=', $this->from)->where('l.entry_day', '<', Ledger::after($this->to));
    }

    /** مستنداتُ العملاء المرحّلة في المدّة بتاريخ الفاتورة */
    public function documents(OdooCompany $s, ?string $from = null): Builder
    {
        return DB::table('odoo_invoices as i')->where('i.odoo_company_id', $s->id)->where('i.state', 'posted')->whereNull('i.removed_at')
            ->where('i.invoice_day', '>=', $from ?? $this->from)->where('i.invoice_day', '<', Ledger::after($this->to));
    }

    /**
     * دفاترُ اليومية التي تُقيَّد فيها قيودُ هذه الشركة: الفرعُ يستعمل دفاترَ الشركة الأمّ في حساب أودو نفسِه.
     *
     * @return array<int, array{0: string, 1: string, 2: bool}> رقمُه ⇒ [نوعُه، اسمُه، ألها وحدَها]
     */
    public static function journals(OdooCompany $s): array
    {
        $out = [];
        foreach (DB::table('odoo_journals')->whereIn('odoo_company_id', self::together($s))->orderBy('odoo_id')->get(['odoo_id', 'type', 'name', 'odoo_company_id']) as $j) $out[(int) $j->odoo_id] = [(string) $j->type, (string) $j->name, $j->odoo_company_id === (string) $s->id];

        return $out;
    }

    /** شركاتُ حساب أودو نفسِه: قد يكون بينها أصلٌ وفروع @return list<string> */
    public static function together(OdooCompany $s): array
    {
        return OdooCompany::query()->where('connection_id', $s->connection_id)->orderBy('odoo_id')->pluck('id')->map('strval')->values()->all();
    }

    /**
     * @param  string|int  $record  رقمُ السجلّ في أودو (القيدُ أو الدفعةُ أو الحساب)، أو الشهر
     * @param  list<array<string, mixed>>  $facts
     * @param  array{identity?: string, state?: string, partner?: mixed, open?: array<string, string>}  $x  `identity` حين لا يكفي رقمُ السجلّ، و`state` ما يُحكم عليه حين لا يكون المبلغ
     * @return array<string, mixed>
     */
    public static function row(string $condition, OdooCompany $s, string $kind, string|int $record, ?string $reference, mixed $day, BigDecimal|string|null $amount, ?string $currency, array $facts = [], array $x = []): array
    {
        $amount = $amount === null ? null : (string) BigDecimal::of($amount)->strippedOfTrailingZeros();
        $day = $day === null ? null : substr((string) $day, 0, 10);

        return ['condition' => $condition, 'source' => (string) $s->id, 'identity' => $x['identity'] ?? (string) $record, 'kind' => $kind, 'record' => (string) $record,
            'reference' => mb_substr(trim((string) $reference) ?: '—', 0, 190), 'day' => $day, 'amount' => $amount, 'currency' => $amount === null ? null : strtoupper((string) $currency),
            'partner' => ($x['partner'] ?? null) === null ? null : (int) $x['partner'], 'facts' => $facts, 'open' => $x['open'] ?? null, 'state' => $x['state'] ?? "{$day}|{$amount}|{$currency}"];
    }

    /** المبلغُ نصّاً عشريّاً بلا أصفارٍ زائدة، كيفما أعاده المحرّك */
    public static function plain(mixed $v): string
    {
        return (string) BigDecimal::of((string) $v)->strippedOfTrailingZeros();
    }

    /** @return array{label: string, type: string, value: string, currency: string} */
    public static function money(string $label, BigDecimal|string $v, ?string $currency): array
    {
        return ['label' => $label, 'type' => 'money', 'value' => (string) BigDecimal::of($v)->strippedOfTrailingZeros(), 'currency' => strtoupper((string) $currency)];
    }

    /** @return array{label: string, type: string, value: string} */
    public static function fact(string $label, string|int|null $v, string $type = 'text'): array
    {
        return ['label' => $label, 'type' => $v === null || $v === '' ? 'text' : $type, 'value' => $v === null || $v === '' ? 'لم يصل من أودو' : ($type === 'day' ? substr((string) $v, 0, 10) : (string) $v)];
    }
}
