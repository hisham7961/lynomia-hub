<?php

namespace App\Support\Metrics\Planning;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * شهورٌ كاملةٌ متتابعة، وبعدها شهرٌ بدأ ولم يكتمل. وحدَها الكاملةُ يُتعلَّم منها ويُقاس عليها.
 *
 * يُسقط من الأوّل: الشهرُ الذي بدأ المستوردُ في وسطه، والشهورُ الخالية قبل أوّل حركة، وكلُّ ما قبل شهرٍ مجهول (سعرُ صرفٍ ناقص)
 * معه. والشهرُ الخالي بعد ذلك صفرٌ حقيقيّ.
 */
final readonly class History
{
    /**
     * @param  list<string>  $months  «2026-03» …، الأقدمُ أوّلاً
     * @param  list<BigDecimal>  $values
     * @param  list<array<int, BigDecimal>>  $upTo  لكلِّ شهرٍ: مجموعُه حتى كلِّ يومٍ منه
     * @param  string  $next  الشهرُ الجاري: التالي لآخر شهرٍ كامل
     * @param  array<int, BigDecimal>  $nextUpTo
     * @param  int  $day  آخرُ يومٍ معلومٍ من الجاري، و0 إن لم يبدأ
     * @param  list<string>  $notes
     * @param  bool  $known  أمعلومٌ ما مضى من الجاري؟
     */
    private function __construct(
        public array $months, public array $values, public array $upTo,
        public string $next, public array $nextUpTo, public int $day,
        public string $asOf, public array $notes,
        public bool $known = true,
    ) {
    }

    /**
     * @param  array<string, BigDecimal|null>  $days  اليومُ ⇒ مبلغُه، وnull = مجهول
     * @param  string  $from  أوّلُ يومٍ مقروء
     * @param  string  $asOf  آخرُ يومٍ مكتمل
     */
    public static function of(array $days, string $from, string $asOf): self
    {
        $first = CarbonImmutable::parse($from, 'UTC');
        if ($first->day !== 1) $first = $first->startOfMonth()->addMonthNoOverflow();
        $end = CarbonImmutable::parse($asOf, 'UTC');
        $current = $end->day === $end->daysInMonth ? $end->startOfMonth()->addMonthNoOverflow() : $end->startOfMonth();

        $months = $values = $upTo = $notes = [];
        for ($m = $first; $m->lessThan($current); $m = $m->addMonthNoOverflow()) {
            [$run, $known] = self::fold($days, $m, $m->daysInMonth);
            if (! $known) {
                $months = $values = $upTo = [];
                $notes = ["شهر {$m->format('Y-m')} ينقصه سعرُ صرف، فالتعلّمُ ممّا بعده."];
                continue;
            }
            if ($months === [] && end($run)->isZero()) continue;
            $months[] = $m->format('Y-m');
            $values[] = end($run);
            $upTo[] = $run;
        }
        $day = $current->greaterThan($end) ? 0 : $end->day;
        [$run, $known] = self::fold($days, $current, $day);

        return new self($months, $values, $upTo, $current->format('Y-m'), $run, $day, $asOf, $notes, $known);
    }

    /** @param array<string, BigDecimal|null> $days @return array{0: array<int, BigDecimal>, 1: bool} المجموعُ حتى كلِّ يوم */
    private static function fold(array $days, CarbonImmutable $month, int $to): array
    {
        $sum = BigDecimal::zero();
        $out = [];
        for ($d = 1; $d <= $to; $d++) {
            $key = $month->setDay($d)->toDateString();
            if (array_key_exists($key, $days)) {
                if ($days[$key] === null) return [[], false];
                $sum = $sum->plus($days[$key]);
            }
            $out[$d] = $sum;
        }

        return [$out, true];
    }

    public function count(): int
    {
        return count($this->months);
    }

    /** ما حصل في الجاري حتى الآن */
    public function soFar(): BigDecimal
    {
        return $this->nextUpTo[$this->day] ?? BigDecimal::zero();
    }

    /** مجموعُ الشهر الكامل حتى يومٍ من الشهر؛ والشهرُ الأقصرُ ينتهي عند آخره */
    public function upTo(int $i, int $day): BigDecimal
    {
        return $day < 1 ? BigDecimal::zero() : $this->upTo[$i][min($day, count($this->upTo[$i]))];
    }

    /** @return array<string, BigDecimal> الشهرُ ⇒ مجموعُه */
    public function byMonth(): array
    {
        return array_combine($this->months, $this->values);
    }

    public static function shift(string $month, int $by): string
    {
        return CarbonImmutable::parse($month . '-01', 'UTC')->addMonthsNoOverflow($by)->format('Y-m');
    }

    public static function daysIn(string $month): int
    {
        return CarbonImmutable::parse($month . '-01', 'UTC')->daysInMonth;
    }
}
