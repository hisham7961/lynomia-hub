<?php

namespace App\Support\Metrics\Books;

use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use App\Support\Money\MoneySum;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **التحصيل**: ما قُبض من العملاء في فترةٍ، بيوم الدفع. يُجمع بعملة الدفاتر، وما بلا سعرٍ مؤرّخٍ يمنع الرقمَ ويُقال عددُه.
 */
final class Receipts
{
    /** «مدفوع» كما تكتبه إصداراتُ أودو: posted حتى 17، ثم paid وin_process */
    public const STATES = ['posted', 'paid', 'in_process', 'reconciled'];

    /** @return array<string, mixed> */
    public static function compare(Books $b, DateRange $range, string $mode = DateRange::PREVIOUS): array
    {
        $w = $b->during('payments', $range, $mode);
        $out = $b->frame('receipts', $w) + ['comparison' => ['mode' => $mode] + ($w->before ?? $w->range)->toArray(), 'comparison_reason' => $w->beforeStop,
            'current' => null, 'previous' => null, 'delta' => null, 'pct' => null, 'pct_reason' => null, 'direction' => 'unknown', 'count' => null, 'unclassified' => null];
        if ($w->stop !== null || $w->before === null) return $out;

        [$now, $count, $unclear] = self::sum($b, $w->range);
        if (! $now->isComplete()) {
            return ['state' => Unavailable::MISSING_EXCHANGE_RATE, 'reason' => Unavailable::text(Unavailable::MISSING_EXCHANGE_RATE, $now->missingInWords())] + $out;
        }
        $before = $w->beforeStop === null ? self::sum($b, $w->before)[0] : null;
        if ($before !== null && ! $before->isComplete()) $out['comparison_reason'] = 'في فترة المقارنة: ' . $before->missingInWords();
        $was = $before !== null && $before->isComplete() ? $before->total() : null;
        if ($unclear > 0) $out['notes'][] = "لا يُعرف عن {$unclear} منها أهي تحويلٌ داخليٌّ أم لا، فعُدّت تحصيلاً.";

        return ['current' => $now->total()->toString(), 'previous' => $was?->toString(), 'count' => $count, 'unclassified' => $unclear]
            + $b->change($now->total()->amount, $was?->amount) + $out;
    }

    /** @return LengthAwarePaginator<int, array<string, mixed>>|null */
    public static function documents(Books $b, DateRange $range, int $page = 1, int $per = Aging::PER_PAGE): ?LengthAwarePaginator
    {
        $lines = self::lines($b, $range);

        return $lines === null ? null : new LengthAwarePaginator(self::told($b, $lines->forPage($page, $per)->get()), self::count($b, $range), $per, $page);
    }

    /** كم دفعة؟ تُعدّ مرّةً في عمر هذا الكائن */
    public static function count(Books $b, DateRange $range): int
    {
        $w = $b->during('payments', $range);

        return $w->stop !== null ? 0 : $b->once("receipts|{$w->range->from()}|{$w->range->to()}", fn () => self::query($b, $w->range)->count());
    }

    /** الدفعاتُ مرتّبةً، الأحدثُ أوّلاً، وبلا اسمٍ لصاحبها. null = لا تُقرأ */
    public static function lines(Books $b, DateRange $range): ?Builder
    {
        $w = $b->during('payments', $range);

        return $w->stop !== null ? null : self::query($b, $w->range)->orderByDesc('p.paid_day')->orderByDesc('p.odoo_id')->orderBy('p.id')
            ->select(['p.odoo_company_id', 'p.connection_id', 'p.name', 'p.paid_day', 'p.partner_odoo_id', 'p.journal_odoo_id', 'p.currency_code', 'p.amount', 'p.internal_transfer']);
    }

    /** دفعاتٌ من `lines` بأطرافها ودفاترها @param Collection<int, \stdClass> $got @return list<array<string, mixed>> */
    public static function told(Books $b, Collection $got): array
    {
        $names = $b->names ? Aging::partners($b, $got->map(fn ($r) => [(string) $r->odoo_company_id, $r->partner_odoo_id])->all()) : [];
        $journals = $b->once('journals', function () use ($b) {
            $out = [];
            foreach (DB::table('odoo_journals')->whereIn('odoo_company_id', $b->sources->pluck('id')->all())->get(['odoo_company_id', 'odoo_id', 'name']) as $j) $out["{$j->odoo_company_id}:{$j->odoo_id}"] = $j->name;

            return $out;
        });

        return array_values($got->map(fn ($r) => ['name' => (string) ($r->name ?: '—'), 'day' => substr((string) $r->paid_day, 0, 10),
            'amount' => Money::of(Ledger::decimal((string) $r->amount), (string) $r->currency_code)->toString(), 'currency' => CurrencyCode::iso((string) $r->currency_code) ?? (string) $r->currency_code,
            'journal' => $journals["{$r->odoo_company_id}:{$r->journal_odoo_id}"] ?? null, 'unclassified' => $r->internal_transfer === null,
            'party' => $names["{$r->odoo_company_id}:{$r->partner_odoo_id}"] ?? null])->all());
    }

    /** @return array{0: MoneySum, 1: int, 2: int} المجموعُ، وعددُ الدفعات، وما جُهل تصنيفُه منها */
    private static function sum(Books $b, DateRange $range): array
    {
        $sum = new MoneySum($b->currency, new CurrencyConverter(new HubExchangeRates()));
        $n = $unclear = 0;
        foreach (self::query($b, $range)->groupBy('p.currency_code', 'p.paid_day')->orderBy('p.paid_day')->orderBy('p.currency_code')
            ->selectRaw('p.currency_code as cur, p.paid_day as day, sum(' . Ledger::exactly('p.amount') . ') as amount, count(*) as n, sum(case when p.internal_transfer is null then 1 else 0 end) as unclear')->get() as $r) {
            $sum = $sum->add(Ledger::decimal($r->amount), (string) $r->cur, substr((string) $r->day, 0, 10));
            $n += (int) $r->n;
            $unclear += (int) $r->unclear;
        }

        return [$sum, $n, $unclear];
    }

    private static function query(Books $b, DateRange $range): Builder
    {
        return DB::table('odoo_payments as p')->whereIn('p.odoo_company_id', $b->sources->pluck('id')->all())->whereNull('p.removed_at')->whereIn('p.state', self::STATES)
            ->where('p.direction', 'inbound')->where('p.party', 'customer')->where(fn ($q) => $q->whereNull('p.internal_transfer')->orWhere('p.internal_transfer', false))
            ->where('p.paid_day', '>=', $range->from())->where('p.paid_day', '<', Ledger::after($range->to()));
    }
}
