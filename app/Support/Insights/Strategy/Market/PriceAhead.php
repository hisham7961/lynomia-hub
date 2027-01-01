<?php

namespace App\Support\Insights\Strategy\Market;

use App\Models\Strategy\CompetitorPrice;
use App\Support\Metrics\Planning\History;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **السعرُ المعلنُ المتوقَّعُ لصنفِ منافس**، من أسعاره المسجّلة بأيامها وحدَها: ما كتبه الناسُ وما أُكّد من صفحةٍ مراقَبة.
 *
 * آخرُ سعرٍ في كلِّ شهرٍ منتهٍ يقوم مقامَه، وشهرٌ لم يقرأ فيه أحدٌ فجوةٌ لا تُملأ. والطريقةُ أبسطُ ما أصاب في الشهور نفسِها،
 * والمدى أبعدُ خطأٍ وقع، فلا شهرَ بلا ثلاث تجاربَ في مثل بُعده. وما لا يكفي يُقال كم ينقصه. لا يقول ما ينويه أحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/{Strategy/Rivals/Outlooks,Intelligence/Forecast/DatedNumbers}.php
 */
final class PriceAhead
{
    /** ثلاثةٌ يُبنى منها وثلاثةٌ يُجرَّب عليها */
    public const LEAST = 6;

    private const TRAIN = 3;

    private const TRIES = 3;

    private const MONTHS = 3;

    private const LOOKS_BACK = 36;

    /** خطأٌ فوق هذا بالمئة من السعر لا يقول أين يذهب */
    private const MOST_ERROR = 25;

    private const METHODS = ['last' => 'يبقى على آخر سعر', 'line' => 'خطٌّ يمرّ وسطَ أسعاره ويمتدّ'];

    /**
     * @param  iterable<CompetitorPrice>  $prices  الأحدثُ أولاً كما في `CompetitorItem::prices`
     * @return array{state: 'ok'|'short'|'steady'|'moved'|'old'|'unsure', said: string, months: list<array{month: string, value: Money, low: Money, high: Money, tries: int, tax: string}>, basis: ?string, missing: int, print: string}
     */
    public static function of(iterable $prices, string $day): array
    {
        $running = substr($day, 0, 7);
        $line = self::line($prices, $running);
        $at = [];
        $current = null;
        foreach ($line as $p) {
            $m = $p->seen_on->format('Y-m');
            if ($m === $running) $current ??= $p;
            else $at[$m] ??= $p;
        }
        ksort($at);
        $n = count($at);
        $months = array_keys($at);
        $last = $n === 0 ? null : $at[$months[$n - 1]];
        $tell = fn (string $state, string $said, int $missing = 0) => self::out($state, $said, [], null, $missing);
        if ($last === null || $n < self::LEAST) {
            $left = self::LEAST - $n;

            return $tell('short', ($n === 0 ? 'لا شهرَ منتهياً سُجّل فيه سعرُه المعلن' : "الشهورُ المنتهيةُ التي سُجّل فيها سعرُه المعلن {$n}") . '، ويلزم التوقعَ ' . self::LEAST . ". بقي {$left}.", $left);
        }
        if ($months[$n - 1] !== History::shift($running, -1)) return $tell('old', "آخرُ شهرٍ سُجّل فيه سعرُه {$months[$n - 1]}، فلا يُتوقَّع منه ما بعد اليوم. سجّل سعرَ كلِّ شهرٍ فيه.");
        if ($current !== null && ! BigDecimal::of($current->amount)->isEqualTo($last->amount)) return $tell('moved', 'تغيّر سعرُه هذا الشهر عن آخر شهرٍ منتهٍ، فالتوقعُ يُبنى حين ينتهي الشهر.');
        $y = [];
        foreach ($at as $m => $p) $y[self::index($m)] = BigDecimal::of($p->amount);
        $same = array_filter($y, fn (BigDecimal $v) => ! $v->isEqualTo($last->amount)) === [];
        if ($same) return $tell('steady', "لم يتغيّر في {$n} " . ($n > 10 ? 'شهراً' : 'أشهرٍ') . " سُجّل فيها، من {$months[0]} إلى {$months[$n - 1]}، فلا شيءَ يُبنى عليه توقعُ تغيُّر.");

        $errors = self::tried($y);
        $size = self::mean(array_values($y));
        $mean = array_map(fn (array $of) => self::mean($of[1] ?? []), $errors);
        $method = $mean['line']->isLessThan($mean['last']) ? 'line' : 'last';
        $off = $mean[$method]->multipliedBy(100)->dividedBy($size, 1, RoundingMode::HalfUp);
        if ($off->isGreaterThan(self::MOST_ERROR)) return $tell('unsure', "سعرُه يتقلّب: لو توقعناه في الشهور الماضية لأخطأنا بـ{$off}٪ في المتوسط، وهذا لا يقول أين يذهب.");

        $out = [];
        $wide = BigDecimal::zero();
        $from = self::index($running);
        for ($h = 1; $h <= self::MONTHS; $h++) {
            $off_h = $errors[$method][$h] ?? [];
            if (count($off_h) < self::TRIES) break;
            $wide = BigDecimal::max($wide, ...$off_h);
            $v = self::say($method, $y, $from + $h - 1);
            $money = fn (BigDecimal $x) => Money::of(BigDecimal::max($x, BigDecimal::zero())->toScale(CurrencyCode::decimals($last->currency), RoundingMode::HalfUp), $last->currency);
            $out[] = ['month' => History::shift($running, $h - 1), 'value' => $money($v), 'low' => $money($v->minus($wide)), 'high' => $money($v->plus($wide)), 'tries' => count($off_h), 'tax' => $last->tax];
        }
        // تجاربُ كلِّ بُعدٍ تُعدّ بالشهر الذي تقع فيه، وفي الفجوات قد لا تبلغ الثلاثَ ولو بلغت الشهورُ الستّة
        if ($out === []) return $tell('short', "سُجّل في {$n} " . ($n > 10 ? 'شهراً' : 'أشهرٍ') . ' بينها فجوات، فلا تكفي لتجربة التوقع عليها. يلزم أن يُسجَّل في شهورٍ متتابعة.', 1);

        return self::out('ok', 'إن بقي الحالُ كما كان. ولا يقول هذا ما ينوونه.', $out, self::METHODS[$method] . ". من أسعار {$n} " . ($n > 10 ? 'شهراً' : 'أشهرٍ') . "، {$months[0]} إلى {$months[$n - 1]}. والمدى أبعدُ خطأٍ وقع حين جُرّب على ما مضى، ومتوسطُ خطئه {$off}٪.", 0);
    }

    /** السعرُ المعلنُ القائمُ بعملةٍ وضريبةٍ واحدة: ما سُجّل منه أكثرُ من غيره، وعند التساوي الأحدث @param iterable<CompetitorPrice> $prices @return list<CompetitorPrice> */
    private static function line(iterable $prices, string $running): array
    {
        $from = History::shift($running, -self::LOOKS_BACK) . '-01';
        $by = [];
        foreach ($prices as $p) {
            $seen = $p->seen_on->toDateString();
            if ($p->withdrawn_at !== null || $p->kind !== 'list' || $seen < $from || ($p->starts_on !== null && $p->starts_on->toDateString() > $seen)) continue;
            $by[$p->currency . '|' . $p->tax][] = $p;
        }
        $best = [];
        foreach ($by as $of) if (count($of) > count($best)) $best = $of;

        return $best;
    }

    /** كلُّ طريقةٍ على ما مضى: ماذا كانت ستقول، وكم أخطأت، لكلِّ بُعد @param array<int, BigDecimal> $y @return array<'last'|'line', array<int, list<BigDecimal>>> */
    private static function tried(array $y): array
    {
        $keys = array_keys($y);
        $out = ['last' => [], 'line' => []];
        for ($k = self::TRAIN; $k < count($keys); $k++) {
            $known = array_slice($y, 0, $k, true);
            foreach (array_slice($keys, $k) as $x) {
                $h = $x - $keys[$k - 1];
                if ($h > self::MONTHS) break;
                foreach (array_keys(self::METHODS) as $m) $out[$m][$h][] = self::say($m, $known, $x)->minus($y[$x])->abs();
            }
        }

        return $out;
    }

    /** @param non-empty-array<int, BigDecimal> $y الشهرُ ⇒ سعرُه */
    private static function say(string $method, array $y, int $x): BigDecimal
    {
        if ($method === 'last') return $y[array_key_last($y)];
        $n = count($y);
        $sx = array_sum(array_keys($y));
        $sxx = array_sum(array_map(fn (int $k) => $k * $k, array_keys($y)));
        $sy = $sxy = BigDecimal::zero();
        foreach ($y as $k => $v) [$sy, $sxy] = [$sy->plus($v), $sxy->plus($v->multipliedBy($k))];
        $b = $sxy->multipliedBy($n)->minus($sy->multipliedBy($sx))->dividedBy($n * $sxx - $sx * $sx, 12, RoundingMode::HalfUp);

        return BigDecimal::max(BigDecimal::zero(), $sy->minus($b->multipliedBy($sx))->dividedBy($n, 12, RoundingMode::HalfUp)->plus($b->multipliedBy($x))->toScale(6, RoundingMode::HalfUp));
    }

    /** @param list<BigDecimal> $of */
    private static function mean(array $of): BigDecimal
    {
        $sum = array_reduce($of, fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());

        return $of === [] ? $sum : $sum->dividedBy(count($of), 6, RoundingMode::HalfUp);
    }

    /** رقمُ الشهر على خطٍّ واحد: الفجوةُ تبقى فجوة */
    private static function index(string $month): int
    {
        return ((int) substr($month, 0, 4) - 2000) * 12 + (int) substr($month, 5, 2);
    }

    /**
     * @param  'ok'|'short'|'steady'|'moved'|'old'|'unsure'  $state
     * @param  list<array{month: string, value: Money, low: Money, high: Money, tries: int, tax: string}>  $months
     * @return array{state: 'ok'|'short'|'steady'|'moved'|'old'|'unsure', said: string, months: list<array{month: string, value: Money, low: Money, high: Money, tries: int, tax: string}>, basis: ?string, missing: int, print: string}
     */
    private static function out(string $state, string $said, array $months, ?string $basis, int $missing): array
    {
        return ['state' => $state, 'said' => $said, 'months' => $months, 'basis' => $basis, 'missing' => $missing,
            'print' => sha1(implode('|', [$state, $said, $basis, ...array_map(fn (array $m) => $m['month'] . $m['value']->toString() . $m['low']->toString() . $m['high']->toString(), $months)]))];
    }
}
