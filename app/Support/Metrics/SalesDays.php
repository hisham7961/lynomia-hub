<?php

namespace App\Support\Metrics;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\Commerce\Kept;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MoneySum;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * **مبيعاتُ كلِّ يومٍ من آخر ثلاثة عشر أسبوعاً**، بالمقياس نفسِه الذي في رأس الشاشة. يقرؤها تقويمُ الأيّام (`Charts\DayGrid`).
 *
 * يومٌ داخل المستورد بلا مستندٍ صفرٌ معلوم. وما قبل أوّل مستند، وما بعد آخر يومٍ مكتمل، وما ينقصه سعرُ صرفٍ: مجهولٌ بسببه.
 */
final class SalesDays
{
    public const WEEKS = 13;

    /** @return array{days: array<string, ?BigDecimal>, from: string, to: string, currency: string, gap: ?string}|null null = لا يُعرف منها يوم، وسببُه مكتوبٌ في رأس الشاشة */
    public static function for(?User $u, string $companyId, MetricDefinition $metric): ?array
    {
        if ($u === null || MirrorScope::denied($u) !== null || ! hub_can($u, $metric->permission, 'v')) return null;

        return self::of(MirrorScope::sources($u, [$companyId]), $metric);
    }

    /** @param Collection<int, OdooCompany> $sources @return array{days: array<string, ?BigDecimal>, from: string, to: string, currency: string, gap: ?string}|null */
    private static function of(Collection $sources, MetricDefinition $metric): ?array
    {
        $c = Coverage::of($sources, $metric->entityGroups);
        $to = CarbonImmutable::now((string) config('app.timezone'))->subDay();
        $from = $to->subWeeks(self::WEEKS)->addDay()->toDateString();
        if (! $c->isOk() || $c->since === null || max($c->since, $from) > $c->asOf || ($currency = SalesMetrics::currencyOf($sources)) === null) return null;

        $facts = new SalesFacts($metric, $sources, $currency, $converter = new CurrencyConverter(new HubExchangeRates()));
        $known = DateRange::of(max($c->since, $from), (string) $c->asOf, 'days');
        $sums = [];
        foreach ((new Kept($sources, $c, $facts))->rows('sales.days.' . $metric->key, $known, fn () => $facts->days($known)) as $r) {
            $day = substr((string) $r->day, 0, 10);
            $sums[$day] ??= new MoneySum($currency, $converter);
            $sums[$day]->add(SalesFacts::exact($r->amount), (string) $r->currency, $day);
        }
        $days = [];
        for ($d = CarbonImmutable::parse($known->from(), 'UTC'); $d->toDateString() <= $known->to(); $d = $d->addDay()) {
            $sum = $sums[$key = $d->toDateString()] ?? null;
            $days[$key] = $sum === null ? BigDecimal::zero() : ($sum->isComplete() ? $sum->total()->amount : null);
        }
        $gap = array_keys(array_filter([
            'سبق أوّلَ مستندٍ مستورد' => $known->from() > $from,
            'لم يكتمل استيرادُه بعد' => $known->to() < $to->toDateString(),
            'ينقصه سعرُ صرف' => in_array(null, $days, true),
        ]));

        return ['days' => $days, 'from' => $from, 'to' => $to->toDateString(), 'currency' => $currency, 'gap' => $gap === [] ? null : implode('، أو ', $gap)];
    }
}
