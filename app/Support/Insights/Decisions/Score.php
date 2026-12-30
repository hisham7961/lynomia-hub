<?php

namespace App\Support\Insights\Decisions;

use Brick\Math\BigDecimal;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Scoring/ScoreDesk.php وScore.php
 *
 * الأجزاءُ المعروفة بأوزانها من ١٠٠. الجزءُ المجهول يبقى مجهولاً: يُخرج وزنَه من الجمع ويُنقص
 * التغطية، ولا يصير صفراً. وتحت أقلِّ تغطيةٍ لا قيمة. والمانعُ يُقال بجانبها ولا يُطوى فيها.
 */
final readonly class Score
{
    /**
     * @param  array<string, array{weight: string, value: ?string, adds: ?string}>  $parts
     * @param  list<string>  $blockers
     */
    private function __construct(public ?string $value, public string $coverage, public array $parts, public array $blockers) {}

    /**
     * @param  array<string, string>  $weights
     * @param  array<string, ?string>  $inputs  من ٠ إلى ١٠٠، أو null لما لا يُعرف
     * @param  list<string>  $blockers
     */
    public static function weigh(array $weights, string $least, array $inputs, array $blockers = []): self
    {
        if ($strange = array_diff(array_keys($inputs), array_keys($weights))) {
            throw new InvalidArgumentException('لا جزء في الرصيد باسم ' . implode('، ', $strange));
        }
        $values = array_map(self::outOfAHundred(...), array_filter($inputs, fn ($v) => $v !== null));
        $all = self::sum($weights);
        if ($all->isZero()) throw new InvalidArgumentException('أوزانٌ مجموعها صفر');
        $known = self::sum(array_intersect_key($weights, $values));
        $coverage = $known->multipliedBy(100)->dividedBy($all);
        $enough = ! $known->isZero() && $coverage->isGreaterThanOrEqualTo($least);
        [$parts, $total] = [[], BigRational::zero()];

        foreach ($weights as $key => $weight) {
            $value = $values[$key] ?? null;
            $adds = $value === null || ! $enough ? null : BigRational::of($value)->multipliedBy($weight)->dividedBy($known);
            if ($adds) $total = $total->plus($adds);
            $parts[$key] = ['weight' => (string) $weight, 'value' => $value === null ? null : (string) $value,
                'adds' => $adds === null ? null : self::rounded($adds, 4)];
        }

        return new self($enough ? self::rounded($total, 2) : null, self::rounded($coverage, 2), $parts, $blockers);
    }

    private static function outOfAHundred(string $value): BigDecimal
    {
        $n = BigDecimal::of($value);
        if ($n->isNegative() || $n->isGreaterThan(100)) throw new InvalidArgumentException("الجزءُ من ٠ إلى ١٠٠، و«{$value}» ليس كذلك");

        return $n;
    }

    /** @param  array<string, string>  $weights */
    private static function sum(array $weights): BigRational
    {
        return array_reduce($weights, fn (BigRational $s, $w) => $s->plus((string) $w), BigRational::zero());
    }

    private static function rounded(BigRational $n, int $places): string
    {
        return (string) $n->toScale($places, RoundingMode::HALF_UP);
    }
}
