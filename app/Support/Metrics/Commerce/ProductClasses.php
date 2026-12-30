<?php

namespace App\Support\Metrics\Commerce;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesFacts;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\Unavailable;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Collection;

/** **أيُّ الأصناف يصنع المبيعات؟** — ABC على `sales.confirmed` لآخر سنةٍ مكتملة، لمن يقرأ المبيعات. الحسابُ في `AbcRanking`. */
final class ProductClasses
{
    /**
     * @return array{state: string, reason: ?string, window: ?array<string, mixed>, currency: ?string, limits: array{0: int, 1: int},
     *     classes: array<string, array{count: int, amount: string, share: ?string}>, entries: array<string, array<string, mixed>>}
     */
    public static function forReader(?User $u, string $companyId): array
    {
        return self::of(MirrorScope::sources($u, [$companyId]), MirrorScope::denied($u) === null ? Unavailable::NO_SOURCE : Unavailable::NOT_PERMITTED);
    }

    /** أسماءُ أصنافٍ خرجت من `entries` لهذا القارئ @param list<string> $keys @return array<string, string> */
    public static function labels(?User $u, string $companyId, array $keys): array
    {
        $sources = MirrorScope::sources($u, [$companyId]);

        return $keys === [] || $sources->isEmpty() ? [] : (new SalesFacts(MetricRegistry::get(MetricRegistry::CONFIRMED), $sources, '', new CurrencyConverter(new HubExchangeRates())))->labels('product', $keys);
    }

    /** للعمل المجدول @return array<string, mixed> */
    public static function forCompany(string $companyId): array
    {
        return self::of(MirrorScope::forCompany($companyId), Unavailable::NO_SOURCE);
    }

    /** @param Collection<int, OdooCompany> $sources */
    private static function of(Collection $sources, string $none): array
    {
        $empty = ['state' => 'ok', 'reason' => null, 'window' => null, 'currency' => null, 'limits' => CommerceSettings::abc(), 'classes' => [], 'entries' => []];
        $no = fn (string $code, ?string $more = null) => ['state' => $code, 'reason' => Unavailable::text($code, $more)] + $empty;
        $coverage = Coverage::of($sources, ['orders'], $none);
        if (! $coverage->isOk()) return $no($coverage->state);
        if (($currency = SalesMetrics::currencyOf($sources)) === null) return $no(Unavailable::CURRENCY_UNKNOWN);
        $empty['currency'] = $currency;
        if (($range = $coverage->window(CustomerBook::YEAR)) === null) return $empty;

        $facts = new SalesFacts(MetricRegistry::get(MetricRegistry::CONFIRMED), $sources, $currency, new CurrencyConverter(new HubExchangeRates()));
        /** @var array<string, Money> $amounts */
        $amounts = [];
        $kept = new Kept($sources, $coverage, $facts);
        foreach ($facts->groups($range, 'product', null, fn (\Closure $read) => $kept->rows('product', $range, $read)) as $key => $sum) {
            if (! $sum->isComplete()) return $no(Unavailable::MISSING_EXCHANGE_RATE, $sum->missingInWords());
            $amounts[$key] = $sum->total();
        }
        $r = AbcRanking::of($amounts, $currency, $empty['limits']);

        return ['window' => $range->toArray(), 'classes' => $r->classes, 'entries' => $r->entries] + $empty;
    }
}
