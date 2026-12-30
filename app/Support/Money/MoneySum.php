<?php

namespace App\Support\Money;

/**
 * يجمع مبالغَ قد تختلف عملاتُها في عملةِ العرض، ويحفظ ما لم يستطع تحويلَه: إمّا دخل كلُّ مبلغٍ أو
 * صار الرقمُ «غير متاح» بسببه — لا مجموعٌ ناقصٌ بصمت.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Money/MoneySum.php
 */
final class MoneySum
{
    private Money $total;

    /** @var array<string, array<string, true>> العملةُ ⇒ أيّامُ السعر الناقص */
    private array $missing = [];

    private int $converted = 0;

    private ?int $oldestRateAge = null;

    public function __construct(private readonly string $currency, private readonly CurrencyConverter $converter)
    {
        $this->total = Money::zero($currency);
    }

    public function add(mixed $amount, string $currency, string $day): self
    {
        $money = Money::of($amount, $currency);
        try {
            $this->total = $this->total->plus($this->converter->convert($money, $this->currency, $day));
            if ($money->currency !== $this->total->currency && ! $money->isZero()) {
                $this->converted++;
                $this->oldestRateAge = max($this->oldestRateAge ?? 0, (int) $this->converter->ageDays($money->currency, $this->total->currency, $day));
            }
        } catch (MissingExchangeRateException $e) {
            $this->missing[$e->from][$e->onDay] = true;
        }

        return $this;
    }

    public function isComplete(): bool
    {
        return $this->missing === [];
    }

    public function total(): Money
    {
        return $this->total;
    }

    /** أحُوِّل شيءٌ من عملةٍ أخرى؟ */
    public function hasConversions(): bool
    {
        return $this->converted > 0;
    }

    public function oldestRateAgeDays(): ?int
    {
        return $this->oldestRateAge;
    }

    /** ما الذي ينقص من يريد إضافتَه: العملاتُ والأيّام */
    public function missingInWords(): ?string
    {
        if ($this->missing === []) return null;
        ksort($this->missing);
        $days = array_keys(array_merge(...array_values($this->missing)));
        sort($days);
        $n = count($days);

        return 'سعرُ الصرف إلى ' . $this->total->currency . ' ناقص: ' . implode('، ', array_keys($this->missing)) . '. '
            . ($n === 1 ? 'في يوم ' . $days[0] : 'عددُ الأيّام: ' . $n . '، بين ' . $days[0] . ' و' . $days[$n - 1]);
    }
}
