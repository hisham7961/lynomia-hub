<?php

namespace App\Support\Money;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * يحوّل مبلغاً بسعر يومه.
 *
 *  - العملةُ نفسُها لا تحتاج سعراً، والصفرُ صفرٌ في كلِّ عملة.
 *  - يُؤخذ أحدثُ سعرٍ لا يتجاوز يومَ المستند وعمرُه `toleranceDays` يوماً أو أقلّ؛ والمباشرُ قبل المقلوب.
 *  - لا اشتقاقَ عبر عملةٍ ثالثة (قاعدةُ محرّك Hub)، ولا سعرَ مفترضاً: الغائبُ يرمي فيصير الرقمُ «غير متاح».
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Money/CurrencyConverter.php
 */
final class CurrencyConverter
{
    public const TOLERANCE_DAYS = 31;

    /** @var array<string, array{rate: BigDecimal, inverted: bool, age: int}|false> */
    private array $memo = [];

    public function __construct(private readonly ExchangeRates $rates, private readonly int $toleranceDays = self::TOLERANCE_DAYS)
    {
    }

    /** @throws MissingExchangeRateException */
    public function convert(Money $money, string $to, string $day): Money
    {
        $to = CurrencyCode::iso($to) ?? $to;
        if ($money->currency === $to) return $money;
        if ($money->isZero()) return Money::zero($to);

        $step = $this->step($money->currency, $to, $day) ?? throw new MissingExchangeRateException($money->currency, $to, $day);

        return Money::of($step['inverted']
            ? $money->amount->dividedBy($step['rate'], Money::SCALE + 6, RoundingMode::HalfUp)
            : $money->amount->multipliedBy($step['rate']), $to);
    }

    /** عمرُ السعر المستعمَل بالأيّام في ذلك اليوم، أو null إن لا سعرَ أو لا تحويل */
    public function ageDays(string $from, string $to, string $day): ?int
    {
        return $from === $to ? null : ($this->step($from, $to, $day)['age'] ?? null);
    }

    /** @return array{rate: BigDecimal, inverted: bool, age: int}|null */
    private function step(string $from, string $to, string $day): ?array
    {
        return ($this->memo["$from>$to@$day"] ??= $this->look($from, $to, $day) ?? false) ?: null;
    }

    private function look(string $from, string $to, string $day): ?array
    {
        foreach ([[$from, $to, false], [$to, $from, true]] as [$f, $t, $inverted]) {
            if (($hit = $this->rates->latest($f, $t, $day)) === null) continue;
            $age = (int) CarbonImmutable::parse($hit['day'])->diffInDays(CarbonImmutable::parse($day));
            if ($age <= $this->toleranceDays) return ['rate' => $hit['rate'], 'inverted' => $inverted, 'age' => $age];
        }

        return null;
    }
}
