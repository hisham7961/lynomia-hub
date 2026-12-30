<?php

namespace App\Support\Metrics\Planning;

use App\Support\Platform\Counted;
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
 * وشركةٌ كبرت يُكبَّر خطؤها القديمُ بقدرها: خطأُ من كانت تبيع ألفاً لا يُقاس به من تبيع ثلاثة. وإن خالف آخرُ شهرٍ أو آخرُ ثلاثةٍ ما قلناه
 * أكثرَ من كلِّ ما قبله مُدّ المدى في جهته (`turn`): أخطاءُ الماضي لا تعرف ما تبدّل لتوّه. ونموٌّ بدأ قليلاً قليلاً منذ شهورٍ لا يسعه المدى: كلُّ ما
 * يُعرف منه أن الواقعَ زاد على القول شهراً بعد شهر (`lean`)، فيُقال.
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

    /** ما يُسأل عنه أتبدّل: آخرُ شهرٍ، وآخرُ ثلاثة. ولا يُقال تبدّل حتى يزيد خطؤه على كلِّ ما قبله بنصفه: دون ذلك يُقال عن شركةٍ لم يتبدّل فيها شيء */
    private const TURNS = [1, self::PICK_STEPS];
    private const TURN_TIMES = '1.5';

    /** خمسةُ أشهرٍ متتابعةٍ أخطأنا فيها في الجهة نفسِها: تقع صدفةً نحو مرّةٍ من كلِّ عشرين */
    private const LEAN = 5;

    /** @var array<int, array<string, list<BigDecimal>|null>> نقطةُ التوقع ⇒ الطريقةُ ⇒ ما بعدها */
    private array $ahead = [];

    /** @param bool $positive لا ينزل عن صفر (مبيعاتٌ مؤكدة)، @param bool $evenly الحصّةُ من الشهر بأيّامه: لرقمٍ يتبدّل إشارتُه */
    private function __construct(private readonly History $h, private readonly int $steps, private readonly bool $positive, private readonly bool $evenly)
    {
    }

    /**
     * @param  int  $steps  عددُ الشهور، أوّلُها الجاري
     * @return array{state: string, reason: ?string, method: ?string, months: list<array{month: string, value: BigDecimal, low: ?BigDecimal, high: ?BigDecimal, sum: BigDecimal, sum_low: ?BigDecimal, sum_high: ?BigDecimal, tries: int}>,
     *     error: ?array{ours: ?string, last_year: ?string, tries: int, better: bool}, turn: ?array{months: int, off: BigDecimal}, lean: ?array{months: int, more: bool},
     *     trials: list<array{from: string, month: string, step: int, method: string, said: BigDecimal, was: BigDecimal}>} `off` ما زاد الواقعُ على القول، سالباً إن نقص
     */
    public static function of(History $h, int $steps, bool $positive = true, bool $evenly = false): array
    {
        $none = ['method' => null, 'months' => [], 'error' => null, 'turn' => null, 'lean' => null, 'trials' => []];
        if (($n = $h->count()) < self::MIN_MONTHS) {
            return ['state' => 'too_short', 'reason' => ($n === 0 ? 'ليس عندنا شهرٌ كامل' : 'عندنا ' . Counted::of($n, 'month') . ' من الشهور الكاملة المتتابعة')
                . '، ويلزم ' . Counted::of(self::MIN_MONTHS, 'month') . ': سنةٌ نرى موسمَها وأربعةُ أشهرٍ نقيس عليها'] + $none;
        }

        return (new self($h, max(1, $steps), $positive, $evenly))->run();
    }

    /** @return array<string, mixed> */
    private function run(): array
    {
        $last = $this->h->count() - 1;
        $trials = $errors = $sums = $off = $real = [];
        $ours = $theirs = $size = BigDecimal::zero();
        $pairs = 0;
        for ($o = self::TRAIN - 1; $o < $last; $o++) {
            $method = $this->pick($o);
            $today = $this->grown($o, $last);
            $said = $this->path($o, $method, $this->h->day, fn (int $day) => $this->h->upTo($o + 1, $day));
            $run = BigDecimal::zero();
            foreach ($said as $k => $v) {
                if ($o + $k + 1 > $last) break;
                $was = $this->h->values[$o + $k + 1];
                $errors[$k][] = $today($v->minus($was)->abs());
                $sums[$k][] = $today(($run = $run->plus($v->minus($was)))->abs());
            }
            // والمقارنةُ بالعام الماضي، والسؤالُ أتبدّل شيء: على توقع الشهر كلِّه قبل أن يبدأ
            $run = BigDecimal::zero();
            foreach (array_slice($this->ahead($o)[$method], 0, self::PICK_STEPS) as $k => $v) {
                if ($o + $k + 1 > $last) break;
                $was = $this->h->values[$o + $k + 1];
                $off[$o][$k + 1] = $today($real[$o][$k + 1] = $run = $run->plus($was->minus($v)));
                $ours = $ours->plus($v->minus($was)->abs());
                $theirs = $theirs->plus($this->ahead($o)[Methods::LAST_YEAR][$k]->minus($was)->abs());
                $size = $size->plus($was->abs());
                $pairs++;
                $trials[] = ['from' => $this->h->months[$o], 'month' => $this->h->months[$o + $k + 1], 'step' => $k + 1, 'method' => $method, 'said' => $v, 'was' => $was];
            }
        }

        $method = $this->pick($last);
        $path = $this->path($last, $method, $this->h->day, fn () => $this->h->soFar());
        $turn = self::turn($off, $last);
        $each = $turn === null ? BigDecimal::zero() : $turn['off']->dividedBy($turn['months'], 6, RoundingMode::HalfUp);
        $months = [];
        $sum = $wide = $wideSum = $moved = BigDecimal::zero();
        $soFar = $this->positive ? $this->h->soFar() : null;
        foreach ($path as $k => $v) {
            $sum = $sum->plus($v);
            $w = self::spread($errors[$k] ?? []);
            $s = self::spread($sums[$k] ?? []);
            // الأبعدُ ليس أيقنَ من الأقرب: أخطاؤه أقلُّ عدداً فقد تصغر صدفةً
            if ($w !== null) $wide = $w = BigDecimal::max($w, $wide);
            if ($s !== null) $wideSum = $s = BigDecimal::max($s, $wideSum);
            $move = $k === 0 ? $each->multipliedBy($this->left($last, $this->h->day))->toScale(6, RoundingMode::HalfUp) : $each;
            $moved = $moved->plus($move);
            [$low, $high] = self::range($v, $w, $move, $k === 0 ? $soFar : ($this->positive ? BigDecimal::zero() : null));
            [$sumLow, $sumHigh] = self::range($sum, $s, $moved, $soFar);
            $months[] = ['month' => History::shift($this->h->next, $k), 'value' => $v, 'low' => $low, 'high' => $high, 'sum' => $sum, 'sum_low' => $sumLow, 'sum_high' => $sumHigh, 'tries' => count($errors[$k] ?? [])];
        }
        $pct = fn (BigDecimal $e) => $size->isZero() ? null : (string) $e->multipliedBy(100)->dividedBy($size, 1, RoundingMode::HalfUp);

        return ['state' => 'ok', 'reason' => null, 'method' => $method, 'months' => $months,
            'error' => ['ours' => $pct($ours), 'last_year' => $pct($theirs), 'tries' => $pairs, 'better' => $ours->isLessThan($theirs)],
            'turn' => $turn === null ? null : ['months' => $turn['months'], 'off' => $real[$last - $turn['months']][$turn['months']]], 'lean' => self::lean($trials), 'trials' => $trials];
    }

    /**
     * @param  BigDecimal|null  $w  ما وسع أخطاءَ الماضي
     * @param  BigDecimal  $moved  ما يزيده بقاءُ الحال على ما تبدّل إليه، أو ينقصه إن كان سالباً
     * @param  BigDecimal|null  $least  لا ينزل المدى عنه
     * @return array{0: ?BigDecimal, 1: ?BigDecimal}
     */
    private static function range(BigDecimal $v, ?BigDecimal $w, BigDecimal $moved, ?BigDecimal $least): array
    {
        if ($w === null) return [null, null];
        [$low, $high] = [$v->minus($w), $v->plus($w)];
        if ($moved->isNegative()) $low = $low->plus($moved);
        else $high = $high->plus($moved);

        return [$least === null ? $low : BigDecimal::max($low, $least), $high];
    }

    /**
     * أتبدّل الحالُ لتوّه؟ ما خالف به آخرُ شهرٍ أو آخرُ ثلاثةٍ ما قلناه قبلها، إن كان أكبرَ من كلِّ خلافٍ سبق. ولا يُقاس بشهورٍ وقع فيها التبدّلُ نفسُه.
     *
     * @param  array<int, array<int, BigDecimal>>  $off  من أيِّ شهرٍ قلنا ⇒ كم شهراً بعده ⇒ ما زاد الواقعُ على القول، مجموعاً
     * @return array{months: int, off: BigDecimal}|null
     */
    private static function turn(array $off, int $last): ?array
    {
        $found = null;
        foreach (self::TURNS as $n) {
            if (($now = $off[$last - $n][$n] ?? null) === null) continue;
            $before = [];
            foreach ($off as $o => $r) if ($o + $n + self::PICK_STEPS <= $last) $before[] = $r[$n]->abs();
            if (count($before) < self::MIN_TRIES || $now->abs()->isLessThanOrEqualTo(BigDecimal::max(...$before)->multipliedBy(self::TURN_TIMES))) continue;
            if ($found === null || $now->abs()->isGreaterThan($found['off']->abs()->multipliedBy($n)->dividedBy($found['months'], 6, RoundingMode::HalfUp))) $found = ['months' => $n, 'off' => $now];
        }

        return $found;
    }

    /**
     * كم شهراً حتى الآن زاد فيها الواقعُ كلَّ مرّةٍ على ما قيل قبلها، أو نقص كلَّ مرّة.
     *
     * @param  list<array{step: int, said: BigDecimal, was: BigDecimal}>  $trials
     * @return array{months: int, more: bool}|null
     */
    private static function lean(array $trials): ?array
    {
        [$n, $side] = [0, 0];
        foreach (array_reverse($trials) as $t) {
            if ($t['step'] !== 1) continue;
            $by = $t['was']->compareTo($t['said']);
            if ($by === 0 || $by === -$side) break;
            $side = $by;
            $n++;
        }

        return $n < self::LEAN ? null : ['months' => $n, 'more' => $side > 0];
    }

    /** خطأُ من كانت أصغرَ بحجمها اليوم. ومن صغرت يبقى خطؤها كما وقع @return \Closure(BigDecimal): BigDecimal */
    private function grown(int $o, int $last): \Closure
    {
        $level = fn (int $at) => Methods::mean(array_map(fn (BigDecimal $v) => $v->abs(), array_slice($this->h->values, max(0, $at - self::TRAIN + 1), min($at + 1, self::TRAIN))));
        [$then, $now] = [$level($o), $level($last)];

        return $then->isZero() || $now->isLessThanOrEqualTo($then) ? fn (BigDecimal $e) => $e : fn (BigDecimal $e) => $e->multipliedBy($now)->dividedBy($then, 6, RoundingMode::HalfUp);
    }

    /**
     * الطريقةُ التي كان اختيارُها ممكناً عند هذا الشهر: كلُّ طريقةٍ تُقاس بأفضل ما قبلها على ما أجابت عنه الاثنتان، وكلُّ هدفٍ منه قد وقع.
     * فطريقةٌ تحتاج تاريخاً أطول لا تُفضَّل لأنها لم تُسأل عن شهرٍ أصعب.
     */
    private function pick(int $at): string
    {
        $best = Methods::LAST_YEAR;
        foreach (array_keys(Methods::ALL) as $m) {
            if ($m === $best || $this->ahead($at)[$m] === null) continue;
            $sum = $than = BigDecimal::zero();
            $n = 0;
            for ($o = self::TRAIN - 1; $o < $at; $o++) {
                [$f, $g] = [$this->ahead($o)[$m], $this->ahead($o)[$best]];
                if ($f === null || $g === null) continue;
                for ($k = 0; $k < self::PICK_STEPS && $o + $k + 1 <= $at; $k++) {
                    $was = $this->h->values[$o + $k + 1];
                    $sum = $sum->plus($f[$k]->minus($was)->abs());
                    $than = $than->plus($g[$k]->minus($was)->abs());
                    $n++;
                }
            }
            if ($n >= self::PICK_PAIRS && $sum->isLessThan($than)) $best = $m;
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
