<?php

namespace App\Support\Metrics\Planning;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * طرقُ التوقع: كلٌّ يشرحها سطرٌ واحد، وناتجُها واحدٌ للمُدخل الواحد. لا عشوائية ولا نموذج مدرَّب.
 *
 * كلُّ طريقةٍ تأخذ شهوراً كاملةً متتابعة وتعيد ما بعدها، أو null إن قلّ التاريخُ عمّا تحتاجه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Forecast/ForecastMethod.php (بلا طرق الطلب المتقطّع: تلك لصنفٍ لا لمبيعات شركة،
 * ومعها «العام الماضي مع النموّ»: ليس فيه طريقةٌ تلحق شركةً تنمو كلَّ شهرٍ بنسبة)
 */
final class Methods
{
    public const LAST_YEAR = 'last_year';
    public const AVERAGE = 'average';
    public const SMOOTHED = 'smoothed';
    public const TREND = 'trend';
    public const SEASONAL = 'seasonal';
    public const GROWTH = 'growth';

    /** الأبسطُ أوّلاً: عند التساوي يُؤخذ السابق */
    public const ALL = [
        self::LAST_YEAR => ['العام الماضي', 'الشهرُ نفسُه من العام الماضي كما كان'],
        self::AVERAGE => ['متوسط آخر ثلاثة أشهر', 'متوسطُ آخر ثلاثة أشهرٍ كاملة، يتكرّر'],
        self::SMOOTHED => ['متوسط يميل إلى الأحدث', 'متوسطُ كلِّ الشهور، وللأحدث وزنٌ أكبر (30%)'],
        self::TREND => ['خط الاتجاه', 'خطٌّ مستقيمٌ يمرّ وسطَ الشهور ويمتدّ'],
        self::SEASONAL => ['الاتجاه مع الموسم', 'خطُّ الاتجاه، ومعه ما يزيده كلُّ شهرٍ من السنة أو ينقصه عادةً'],
        self::GROWTH => ['العام الماضي مع النموّ', 'الشهرُ نفسُه من العام الماضي، مضروباً في نموّ آخر ثلاثة أشهرٍ عن مثلها قبل سنة'],
    ];

    private const SCALE = 6;
    private const YEAR = 12;
    private const WINDOW = 3;
    private const ALPHA = '0.3';

    /** أكثرُ من ثلاثة أضعافٍ في سنةٍ قفزةٌ لا نموّ: ضربُها فيما بعدها يعدّها مرّتين */
    private const MOST_GROWTH = 3;

    public static function label(string $method): string
    {
        return self::ALL[$method][0];
    }

    /** @param list<BigDecimal> $y @return list<BigDecimal>|null */
    public static function ahead(string $method, array $y, int $steps): ?array
    {
        return match ($method) {
            self::LAST_YEAR => self::lastYear($y, $steps),
            self::AVERAGE => count($y) < self::WINDOW ? null : array_fill(0, $steps, self::mean(array_slice($y, -self::WINDOW))),
            self::SMOOTHED => self::smoothed($y, $steps),
            self::TREND => count($y) < self::YEAR ? null : self::line($y, $steps),
            self::SEASONAL => self::seasonal($y, $steps),
            self::GROWTH => self::growth($y, $steps),
            default => throw new \InvalidArgumentException("طريقةٌ غيرُ معروفة: {$method}"),
        };
    }

    /** @param list<BigDecimal> $y @return list<BigDecimal>|null */
    private static function lastYear(array $y, int $steps): ?array
    {
        if (($n = count($y)) < self::YEAR) return null;

        return array_map(fn (int $h) => $y[$n - self::YEAR + $h % self::YEAR], range(0, $steps - 1));
    }

    /** @param list<BigDecimal> $y @return list<BigDecimal>|null */
    private static function growth(array $y, int $steps): ?array
    {
        $n = count($y);
        if ($n < self::YEAR + self::WINDOW) return null;
        $sum = fn (int $from) => array_reduce(array_slice($y, $from, self::WINDOW), fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());
        [$now, $then] = [$sum($n - self::WINDOW), $sum($n - self::WINDOW - self::YEAR)];
        if (! $now->isPositive() || ! $then->isPositive() || $now->isGreaterThan($then->multipliedBy(self::MOST_GROWTH)) || $then->isGreaterThan($now->multipliedBy(self::MOST_GROWTH))) return null;

        return array_map(fn (BigDecimal $v) => $v->multipliedBy($now)->dividedBy($then, self::SCALE, RoundingMode::HalfUp), (array) self::lastYear($y, $steps));
    }

    /** @param list<BigDecimal> $y @return list<BigDecimal>|null */
    private static function smoothed(array $y, int $steps): ?array
    {
        if (count($y) < self::WINDOW) return null;
        $level = $y[0];
        foreach (array_slice($y, 1) as $v) $level = $level->plus($v->minus($level)->multipliedBy(self::ALPHA))->toScale(self::SCALE, RoundingMode::HalfUp);

        return array_fill(0, $steps, $level);
    }

    /** المربّعاتُ الصغرى @param list<BigDecimal> $y @return list<BigDecimal> */
    private static function line(array $y, int $steps): array
    {
        [$a, $b] = self::fit($y);
        $n = count($y);

        return array_map(fn (int $h) => $a->plus($b->multipliedBy($n + $h))->toScale(self::SCALE, RoundingMode::HalfUp), range(0, $steps - 1));
    }

    /** @param list<BigDecimal> $y @return array{0: BigDecimal, 1: BigDecimal} القاطعُ والميل */
    private static function fit(array $y): array
    {
        $n = count($y);
        $sx = intdiv($n * ($n - 1), 2);
        $sxx = intdiv($n * ($n - 1) * (2 * $n - 1), 6);
        $sy = $sxy = BigDecimal::zero();
        foreach ($y as $i => $v) {
            $sy = $sy->plus($v);
            $sxy = $sxy->plus($v->multipliedBy($i));
        }
        $b = $sxy->multipliedBy($n)->minus($sy->multipliedBy($sx))->dividedBy($n * $sxx - $sx * $sx, 12, RoundingMode::HalfUp);

        return [$sy->minus($b->multipliedBy($sx))->dividedBy($n, 12, RoundingMode::HalfUp), $b];
    }

    /**
     * أثرُ كلِّ شهرٍ من السنة = متوسطُ بعده عن المتوسط المتحرّك المركزيّ لاثني عشر شهراً، ومجموعُ الآثار صفر.
     * سنتان على الأقلّ: من سنةٍ واحدة لا يُعرف أموسمٌ هو أم صدفة.
     *
     * @param  list<BigDecimal>  $y
     * @return list<BigDecimal>|null
     */
    private static function seasonal(array $y, int $steps): ?array
    {
        $n = count($y);
        if ($n < 2 * self::YEAR) return null;
        $half = intdiv(self::YEAR, 2);
        $gaps = array_fill(0, self::YEAR, []);
        for ($i = $half; $i < $n - $half; $i++) {
            $sum = $y[$i - $half]->plus($y[$i + $half])->dividedBy(2, self::SCALE, RoundingMode::HalfUp);
            for ($k = $i - $half + 1; $k < $i + $half; $k++) $sum = $sum->plus($y[$k]);
            $gaps[$i % self::YEAR][] = $y[$i]->minus($sum->dividedBy(self::YEAR, self::SCALE, RoundingMode::HalfUp));
        }
        $offsets = array_map(fn (array $g) => self::mean($g), $gaps);
        $level = self::mean(array_values($offsets));
        $offsets = array_map(fn (BigDecimal $o) => $o->minus($level), $offsets);
        $plain = [];
        foreach ($y as $i => $v) $plain[] = $v->minus($offsets[$i % self::YEAR]);

        return array_map(fn (BigDecimal $v, int $h) => $v->plus($offsets[($n + $h) % self::YEAR]), self::line($plain, $steps), range(0, $steps - 1));
    }

    /** @param list<BigDecimal> $v */
    public static function mean(array $v): BigDecimal
    {
        $sum = array_reduce($v, fn (BigDecimal $c, BigDecimal $x) => $c->plus($x), BigDecimal::zero());

        return $v === [] ? $sum : $sum->dividedBy(count($v), self::SCALE, RoundingMode::HalfUp);
    }
}
