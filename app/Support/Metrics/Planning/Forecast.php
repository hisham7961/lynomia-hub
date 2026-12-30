<?php

namespace App\Support\Metrics\Planning;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **كم نتوقع، وكم أخطأنا حين توقعنا من قبل.**
 *
 * يُعاد الماضي شهراً شهراً: عند كلِّ شهرٍ مضى تُختار الطريقةُ بأخطاء ما كان معلوماً يومَها وحدَه، ثم يُتوقَّع ما بعده، ثم يُقاس الفرقُ
 * عمّا وقع. فالخطأُ المنشور خطأُ الاختيار نفسِه على شهورٍ لم يرها، لا خطأُ أفضل الطرق على الشهور التي اختيرت بها (وهو ما يفعله الأصل،
 * وصُحّح هنا). وبجانبه خطأُ «العام الماضي» على الشهور نفسِها: إن لم نسبقه قلنا ذلك.
 *
 * والمدى ما وسع أربعَ مرّاتٍ من كلِّ خمسٍ من تلك الأخطاء على البعد نفسِه، بلا توزيعٍ مفترض. وبعدٌ لم يُقس أربعَ مرّاتٍ بلا مدى.
 *
 * والشهرُ الجاري = ما حصل حتى الآن + ما بقي من توقعه: ناقصَ حصّة ما يُباع عادةً حتى هذا اليوم من الشهر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Forecast/{ForecastEngine,Accuracy}.php
 */
final class Forecast
{
    /** سنةٌ نرى موسمَها، وأربعةُ أشهرٍ نقيس عليها */
    public const MIN_MONTHS = 16;

    public const MIN_TRIES = 4;

    private const TRAIN = 12;
    private const PICK_STEPS = 3;
    private const PICK_PAIRS = 6;
    private const SHARE_MONTHS = 12;

    /** @var array<int, array<string, list<BigDecimal>|null>> نقطةُ التوقع ⇒ الطريقةُ ⇒ ما بعدها */
    private array $ahead = [];

    /** @param bool $positive لا ينزل عن صفر (مبيعاتٌ مؤكدة)، @param bool $evenly الحصّةُ من الشهر بأيّامه: لرقمٍ يتبدّل إشارتُه */
    private function __construct(private readonly History $h, private readonly int $steps, private readonly bool $positive, private readonly bool $evenly)
    {
    }

    /**
     * @param  int  $steps  عددُ الشهور، أوّلُها الجاري
     * @return array{state: string, reason: ?string, method: ?string, months: list<array{month: string, value: BigDecimal, low: ?BigDecimal, high: ?BigDecimal, sum: BigDecimal, sum_low: ?BigDecimal, sum_high: ?BigDecimal, tries: int}>,
     *     error: ?array{ours: ?string, last_year: ?string, tries: int, better: bool}, trials: list<array{from: string, month: string, step: int, method: string, said: BigDecimal, was: BigDecimal}>}
     */
    public static function of(History $h, int $steps, bool $positive = true, bool $evenly = false): array
    {
        $none = ['method' => null, 'months' => [], 'error' => null, 'trials' => []];
        if (($n = $h->count()) < self::MIN_MONTHS) {
            return ['state' => 'too_short', 'reason' => 'لا نتوقع بعد: عندنا ' . ($n === 0 ? 'لا شهرَ كاملاً' : \App\Support\Platform\Counted::of($n, 'month') . ' من الشهور الكاملة المتتابعة')
                . '، ويلزم ' . \App\Support\Platform\Counted::of(self::MIN_MONTHS, 'month') . ': سنةٌ نرى موسمَها وأربعةُ أشهرٍ نقيس عليها'] + $none;
        }

        return (new self($h, max(1, $steps), $positive, $evenly))->run();
    }

    /** @return array<string, mixed> */
    private function run(): array
    {
        $last = $this->h->count() - 1;
        $trials = $errors = $sums = [];
        $ours = $theirs = $size = BigDecimal::zero();
        $pairs = 0;
        for ($o = self::TRAIN - 1; $o < $last; $o++) {
            $method = $this->pick($o);
            $said = $this->path($o, $method, $this->h->day, fn (int $day) => $this->h->upTo($o + 1, $day));
            $run = BigDecimal::zero();
            foreach ($said as $k => $v) {
                if ($o + $k + 1 > $last) break;
                $was = $this->h->values[$o + $k + 1];
                $errors[$k][] = $v->minus($was)->abs();
                $sums[$k][] = ($run = $run->plus($v->minus($was)))->abs();
            }
            // المقارنةُ بالعام الماضي على توقع الشهر كلِّه قبل أن يبدأ
            foreach (array_slice($this->path($o, $method, 0), 0, self::PICK_STEPS) as $k => $v) {
                if ($o + $k + 1 > $last) break;
                $was = $this->h->values[$o + $k + 1];
                $ours = $ours->plus($v->minus($was)->abs());
                $theirs = $theirs->plus($this->ahead($o)[Methods::LAST_YEAR][$k]->minus($was)->abs());
                $size = $size->plus($was->abs());
                $pairs++;
                $trials[] = ['from' => $this->h->months[$o], 'month' => $this->h->months[$o + $k + 1], 'step' => $k + 1, 'method' => $method, 'said' => $v, 'was' => $was];
            }
        }

        $method = $this->pick($last);
        $path = $this->path($last, $method, $this->h->day, fn () => $this->h->soFar());
        $months = [];
        $sum = $wide = $wideSum = BigDecimal::zero();
        $soFar = $this->positive ? $this->h->soFar() : null;
        foreach ($path as $k => $v) {
            $sum = $sum->plus($v);
            $w = self::spread($errors[$k] ?? []);
            $s = self::spread($sums[$k] ?? []);
            // الأبعدُ ليس أيقنَ من الأقرب: أخطاؤه أقلُّ عدداً فقد تصغر صدفةً
            if ($w !== null) $wide = $w = BigDecimal::max($w, $wide);
            if ($s !== null) $wideSum = $s = BigDecimal::max($s, $wideSum);
            $least = $k === 0 ? $soFar : ($this->positive ? BigDecimal::zero() : null);
            $months[] = ['month' => History::shift($this->h->next, $k), 'value' => $v, 'low' => self::low($v, $w, $least), 'high' => $w === null ? null : $v->plus($w),
                'sum' => $sum, 'sum_low' => self::low($sum, $s, $soFar), 'sum_high' => $s === null ? null : $sum->plus($s), 'tries' => count($errors[$k] ?? [])];
        }
        $pct = fn (BigDecimal $e) => $size->isZero() ? null : (string) $e->multipliedBy(100)->dividedBy($size, 1, RoundingMode::HalfUp);

        return ['state' => 'ok', 'reason' => null, 'method' => $method, 'months' => $months,
            'error' => ['ours' => $pct($ours), 'last_year' => $pct($theirs), 'tries' => $pairs, 'better' => $ours->isLessThan($theirs)], 'trials' => $trials];
    }

    private static function low(BigDecimal $v, ?BigDecimal $w, ?BigDecimal $least): ?BigDecimal
    {
        return $w === null ? null : ($least === null ? $v->minus($w) : BigDecimal::max($v->minus($w), $least));
    }

    /**
     * الطريقةُ التي كان اختيارُها ممكناً عند هذا الشهر: الأقلُّ خطأً نسبةً إلى «العام الماضي» على الأزواج نفسِها، وكلُّ هدفٍ منها قد وقع.
     */
    private function pick(int $at): string
    {
        [$best, $bestSum, $bestLast] = [Methods::LAST_YEAR, BigDecimal::one(), BigDecimal::one()];
        foreach (array_keys(Methods::ALL) as $m) {
            if ($m === Methods::LAST_YEAR) continue;
            $sum = $year = BigDecimal::zero();
            $n = 0;
            for ($o = self::TRAIN - 1; $o < $at; $o++) {
                if (($f = $this->ahead($o)[$m]) === null) continue;
                for ($k = 0; $k < self::PICK_STEPS && $o + $k + 1 <= $at; $k++) {
                    $was = $this->h->values[$o + $k + 1];
                    $sum = $sum->plus($f[$k]->minus($was)->abs());
                    $year = $year->plus($this->ahead($o)[Methods::LAST_YEAR][$k]->minus($was)->abs());
                    $n++;
                }
            }
            if ($n >= self::PICK_PAIRS && $sum->multipliedBy($bestLast)->isLessThan($bestSum->multipliedBy($year))) [$best, $bestSum, $bestLast] = [$m, $sum, $year];
        }

        return $best;
    }

    /** ما تقوله كلُّ طريقةٍ من هذا الشهر وما قبله وحدَه @return array<string, list<BigDecimal>|null> */
    private function ahead(int $o): array
    {
        return $this->ahead[$o] ??= (function () use ($o) {
            $y = array_slice($this->h->values, 0, $o + 1);
            $out = [];
            foreach (array_keys(Methods::ALL) as $m) {
                $f = Methods::ahead($m, $y, max($this->steps, self::PICK_STEPS));
                $out[$m] = $f === null || ! $this->positive ? $f : array_map(fn (BigDecimal $v) => BigDecimal::max($v, BigDecimal::zero()), $f);
            }

            return $out;
        })();
    }

    /** @param (\Closure(int): BigDecimal)|null $soFar ما حصل في الشهر التالي حتى ذلك اليوم @return list<BigDecimal> */
    private function path(int $o, string $method, int $day, ?\Closure $soFar = null): array
    {
        $f = array_slice($this->ahead($o)[$method], 0, $this->steps);
        if ($day > 0 && $soFar !== null) $f[0] = $soFar($day)->plus($f[0]->multipliedBy($this->left($o, $day))->toScale(6, RoundingMode::HalfUp));

        return $f;
    }

    /** ما يبقى من الشهر بعد هذا اليوم عادةً، من الشهور حتى `$o` وحدَها */
    private function left(int $o, int $day): BigDecimal
    {
        $past = $whole = BigDecimal::zero();
        if (! $this->evenly) {
            for ($i = max(0, $o - self::SHARE_MONTHS + 1); $i <= $o; $i++) {
                $past = $past->plus($this->h->upTo($i, $day));
                $whole = $whole->plus($this->h->values[$i]);
            }
        }
        $days = History::daysIn(History::shift($this->h->months[$o], 1));
        $share = $whole->isPositive() ? $past->dividedBy($whole, 8, RoundingMode::HalfUp) : BigDecimal::of(min($day, $days))->dividedBy($days, 8, RoundingMode::HalfUp);

        return BigDecimal::one()->minus(BigDecimal::max(BigDecimal::zero(), BigDecimal::min(BigDecimal::one(), $share)));
    }

    /** ما وسع أربعةَ أخماس الأخطاء @param list<BigDecimal> $errors */
    private static function spread(array $errors): ?BigDecimal
    {
        $n = count($errors);
        if ($n < self::MIN_TRIES) return null;
        usort($errors, fn (BigDecimal $a, BigDecimal $b) => $a->compareTo($b));

        return $errors[min($n, intdiv(4 * ($n + 1) + 4, 5)) - 1];
    }
}
