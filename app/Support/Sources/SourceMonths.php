<?php

namespace App\Support\Sources;

use App\Models\Mirror\OdooCheck;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Money\CurrencyCode;
use App\Support\Sources\Odoo\SourceCheck;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * **رقمٌ واحدٌ شهراً شهراً: ما قاله أودو وما عندنا والفرق.** يقرأ ما حفظته المطابقةُ اليوميّة ولا يسأل أودو.
 *
 * والمفوترُ هنا بتعريف «مبيعات الشركة» نفسِه (فواتيرُ البيع ناقص مرتجعاتها)، فرقمُ الشهر في الشاشتين واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Reconciliation/DiscrepancyReport.php
 */
final class SourceMonths
{
    private const SALE = ['out_invoice' => 1, 'out_refund' => -1];

    /**
     * الرقمُ ⇒ [اسمُه، مقياسُه، عمودُه إن جمع المقياسُ عمودين، ما يُجمع من مفاتيحه بإشارته (فارغٌ = كلُّها)].
     * وفواتيرُ المورّدين لا تُستورد مستندات: تُقابَل سطورُها في الدفتر وفي المتبقّي علينا.
     */
    public const FIGURES = [
        'invoiced' => ['المفوتر قبل الضريبة', 'invoices', 'amount_untaxed', self::SALE],
        'sales_tax' => ['ضريبة فواتير البيع', 'invoices', 'amount_tax', self::SALE],
        'orders' => ['أوامر البيع المؤكّدة قبل الضريبة', 'orders', null, []],
        'paid_in' => ['الدفعات الداخلة', 'payments', null, ['inbound' => 1]],
        'paid_out' => ['الدفعات الخارجة', 'payments', null, ['outbound' => 1]],
        'debit' => ['مجموع المدين في الدفتر', 'ledger', 'debit', []],
        'credit' => ['مجموع الدائن في الدفتر', 'ledger', 'credit', []],
        'receivable' => ['المتبقّي لنا على العملاء', 'receivable', null, []],
        'payable' => ['المتبقّي علينا للمورّدين', 'payable', null, []],
        'stock' => ['كميّات المخزون', 'stock', null, []],
        'purchases' => ['أوامر الشراء المؤكّدة قبل الضريبة', 'purchases', null, []],
        'products' => ['عدد الأصناف', 'products', null, []],
        'customers' => ['عدد العملاء في الأوامر والفواتير', 'partners', null, []],
    ];

    /** أعدادٌ لا مبالغ */
    private const COUNTED = ['stock', 'products', 'partners'];

    /** ما يُعرض لهذا القارئ في هذه الشركة، وبلا شركةٍ ما يُعرض له في واحدةٍ منها على الأقلّ @return array<string, string> */
    public static function figures(User $u, ?string $companyId): array
    {
        $out = $on = [];
        $only = $companyId === null ? null : [$companyId];
        foreach (self::FIGURES as $key => [$label, $measure]) {
            $area = self::area($measure);
            $on[$area] ??= ($area === '' ? MirrorScope::hubCompanies($u, $only) : MirrorScope::areaCompanies($area, $u, $only)) !== [];
            if ($on[$area] && ($measure !== 'payments' || Books::seesCash($u)) && ($key !== 'sales_tax' || Books::seesTax($u))) $out[$key] = $label;
        }

        return $out;
    }

    /**
     * @return array{label: string, now: bool, money: bool, rows: list<array{day: string, currency: ?string, source: ?string, mirror: ?string, diff: ?string, state: string, plain: bool, text: string, records: array{0: ?int, 1: ?int}, at: CarbonImmutable}>, off: int}|null null = ليس له
     */
    public static function of(User $u, string $companyId, string $figure): ?array
    {
        if (! isset(self::figures($u, $companyId)[$figure])) return null;
        [$label, $measure, $col, $take] = self::FIGURES[$figure];
        $area = self::area($measure);
        $sources = $area === '' ? MirrorScope::sources($u, [$companyId]) : MirrorScope::areaSources($area, $u, [$companyId]);
        $rows = [];
        $q = OdooCheck::query()->where('measure', $measure);
        $q->whereIn('odoo_company_id', $sources->pluck('id')->all())->orderByDesc('from_day')->orderBy('id');
        foreach ($q->get() as $c) {
            foreach (self::amounts($c, $col, $take) as $currency => $a) $rows[] = self::row($c, (string) $currency, $a);
        }

        return ['label' => $label, 'now' => isset(SourceCheck::AS_NOW[$measure]), 'money' => ! in_array($measure, self::COUNTED, true), 'rows' => $rows,
            'off' => count(array_filter($rows, fn (array $r) => $r['state'] === 'differs'))];
    }

    /** أوّلُ رقمٍ يُفتح لمقياس */
    public static function figureOf(string $measure): string
    {
        foreach (self::FIGURES as $key => $f) if ($f[1] === $measure) return $key;

        throw new \LogicException("مقياسٌ بلا رقم: {$measure}");
    }

    private static function area(string $measure): string
    {
        foreach (SourceCheck::PARTS as $p) if (in_array($measure, $p['measures'], true)) return (string) $p['area'];

        throw new \LogicException("مقياسٌ بلا مجال: {$measure}");
    }

    /**
     * مبلغا كلِّ عملةٍ من مفاتيح المجموع (`عملة|نوع|عمود`).
     *
     * @param  array<string, int>  $take
     * @return array<string, ?array{0: BigDecimal, 1: BigDecimal}> null = لم يُجمع، أو قورن قبل أن يُسأل عن هذا العمود
     */
    private static function amounts(OdooCheck $c, ?string $col, array $take): array
    {
        $out = [];
        foreach ($c->totals ?? [] as $t) {
            $parts = explode('|', $t['key']);
            if ($c->measure === 'invoices' && count($parts) < 3) return ['' => null];
            $sign = $take === [] ? 1 : ($take[$parts[1] ?? ''] ?? 0);
            if ($sign === 0 || ($col !== null && end($parts) !== $col)) continue;
            $currency = $parts[0] === 'quantity' ? '' : $parts[0];
            $out[$currency] ??= [BigDecimal::zero(), BigDecimal::zero()];
            $out[$currency] = [$out[$currency][0]->plus(BigDecimal::of($t['source'])->multipliedBy($sign)), $out[$currency][1]->plus(BigDecimal::of($t['mirror'])->multipliedBy($sign))];
        }

        return $out === [] ? ['' => $c->status === 'unavailable' ? null : [BigDecimal::zero(), BigDecimal::zero()]] : $out;
    }

    /** @param ?array{0: BigDecimal, 1: BigDecimal} $a @return array<string, mixed> */
    private static function row(OdooCheck $c, string $currency, ?array $a): array
    {
        $diff = $a === null ? null : $a[1]->minus($a[0]);
        $same = $a !== null && SourceCheck::close((string) $a[0], (string) $a[1]);
        $words = SourceCheck::words((int) $c->missing, (int) $c->extra, (int) $c->changed);
        // الحالُ لهذا الرقم، والسجلاتُ للمقياس كلِّه: قد يكون الناقصُ من نوعٍ آخر
        [$state, $text] = match (true) {
            $c->status === 'unavailable' => ['unavailable', (string) ($c->reason ?: 'لم يجمعه أودو')],
            $a === null => ['pending', 'يُقابَل في المطابقة القادمة'],
            $c->source_count === 0 && $c->mirror_count === 0 => ['agrees', 'لا سجلَّ في الجانبين'],
            $c->status === 'agrees' => ['agrees', 'يطابق'],
            $same => ['agrees', 'يطابق. وفي سجلاته ' . ($words ?: 'ما تبدّل بعد آخر استيراد')],
            $c->status === 'moved' => ['moved', 'تبدّل في أودو بعد آخر استيراد، ويلحقه التالي'],
            default => ['differs', ($words ?: 'لا يطابق') . ($c->reason ? '. ' . $c->reason : '')],
        };

        return ['day' => substr((string) (isset(SourceCheck::AS_NOW[$c->measure]) ? $c->to_day : $c->from_day), 0, 10), 'currency' => $currency === '' ? null : $currency,
            'source' => $a === null ? null : self::written($a[0], $currency), 'mirror' => $a === null ? null : self::written($a[1], $currency), 'diff' => $diff === null ? null : self::written($same ? BigDecimal::zero() : $diff, $currency),
            'state' => $state, 'plain' => $c->status === 'agrees', 'text' => $text, 'records' => [$c->source_count === null ? null : (int) $c->source_count, $c->mirror_count === null ? null : (int) $c->mirror_count],
            'at' => CarbonImmutable::parse((string) $c->checked_at, (string) config('app.timezone'))];
    }

    /** بمنازل عملته، ولا يُقرَّب ما زاد عليها */
    public static function written(BigDecimal|string $v, string $currency): string
    {
        $v = BigDecimal::of($v)->strippedOfTrailingZeros();
        $places = ($iso = CurrencyCode::iso($currency)) === null ? 0 : CurrencyCode::decimals($iso);

        return (string) ($v->getScale() < $places ? $v->toScale($places) : $v);
    }
}
