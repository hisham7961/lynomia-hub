<?php

namespace App\Support\Group;

use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MissingExchangeRateException;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/Working/Rates.php
 *
 * سعرُ يومٍ ومتوسّطُ فترة، ممّا سُجّل في Hub وحدَه. ويومٌ بلا سعرٍ يوقف الرقمَ باسمه: لا يُؤخذ متوسّطٌ من بعض الأيّام.
 */
final class GroupRates
{
    /** يُحوَّل مليونٌ لا واحد: السعرُ المقلوبُ يُقرَّب إلى ستِّ منازل، فتبقى له اثنتا عشرة */
    private const UNIT = 1_000_000;

    private readonly CurrencyConverter $converter;

    /** @var array<string, BigDecimal> */
    private array $read = [];

    public function __construct(?CurrencyConverter $converter = null)
    {
        $this->converter = $converter ?? new CurrencyConverter(new HubExchangeRates());
    }

    /** @throws MissingExchangeRateException */
    public function on(string $from, string $to, string $day): BigDecimal
    {
        return $from === $to ? BigDecimal::one() : $this->read["$from>$to@$day"] ??= $this->converter->convert(Money::of((string) self::UNIT, $from), $to, $day)->amount->dividedByExact(self::UNIT);
    }

    /** متوسّطُ أيّام الفترة كلِّها @throws MissingExchangeRateException */
    public function average(string $from, string $to, string $start, string $end): BigDecimal
    {
        if ($from === $to) return BigDecimal::one();
        $sum = BigDecimal::zero();
        $n = 0;
        for ($d = CarbonImmutable::parse($start, 'UTC'); $d->toDateString() <= $end; $d = $d->addDay()) {
            $sum = $sum->plus($this->on($from, $to, $d->toDateString()));
            $n++;
        }

        return $sum->dividedBy($n, 12, RoundingMode::HalfUp);
    }
}
