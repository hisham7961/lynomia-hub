<?php

namespace App\Support\Money;

use App\Support\Finance\Currency;
use Brick\Math\BigDecimal;

/**
 * أسعارُ Hub القائمة (`currency_rates` عبر `Currency`) بأسماءِ عملاتٍ موحَّدة: سعرٌ سُجّل «دولار ← د.ك»
 * هو سعرُ USD ← KWD. وإن سُجّل اليومُ نفسُه بالاسمين فالمكتوبُ برمز ISO يغلب.
 */
final class HubExchangeRates implements ExchangeRates
{
    /** @var array<string, array<string, BigDecimal>>|null زوج ⇒ يوم ⇒ سعر، مرتَّباً باليوم */
    private ?array $series = null;

    public function latest(string $from, string $to, string $day): ?array
    {
        $found = null;
        foreach ($this->series()[$from . '>' . $to] ?? [] as $on => $rate) {
            if ($on > $day) break;
            $found = ['rate' => $rate, 'day' => $on];
        }

        return $found;
    }

    private function series(): array
    {
        if ($this->series !== null) return $this->series;
        $plain = $iso = [];
        foreach (Currency::quotes() as $q) {
            $f = CurrencyCode::iso($q['from']);
            $t = CurrencyCode::iso($q['to']);
            if ($f === null || $t === null || $f === $t) continue;
            $rate = BigDecimal::of($q['rate']);
            if (! $rate->isPositive()) continue;
            if ($q['from'] === $f && $q['to'] === $t) $iso[$f . '>' . $t][$q['as_of']] = $rate;
            else $plain[$f . '>' . $t][$q['as_of']] = $rate;
        }
        foreach ($iso as $pair => $days) $plain[$pair] = $days + ($plain[$pair] ?? []);
        foreach ($plain as &$days) ksort($days);

        return $this->series = $plain;
    }
}
