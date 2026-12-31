<?php

namespace App\Support\Reports\Charts;

use App\Support\Money\Percent;
use App\Support\Money\ShortAmount;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **كلٌّ مقسومٌ بلاطاً بقدر أجزائه**: لأجزاءٍ كثيرةٍ يطول بها الجدول ويُراد أن يُرى الكبيرُ منها دفعةً واحدة.
 *
 * البلاطُ أقربُ ما يكون إلى المربّع لأن العينَ لا تقارن شريطاً بمربّع. وله قياسان: شاشةٌ عريضةٌ وأخرى ضيّقة. والمواضعُ مئويّةٌ من
 * بداية السطر. وما ليس موجباً لا مساحةَ له: يُسمّى تحت الرسم بمبلغه، ولا يدخل في الحِصص.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/charts/squares.js (Bruls, Huizing, van Wijk: Squarified Treemaps, 2000)
 */
final class Tiles
{
    public const SHOWN = 14;
    /** العرضُ إلى الطول، كما في `rest.css` */
    private const SHAPES = ['wide' => 2.6, 'slim' => 0.8];

    /** بالتقريب، ليُعرف أيسع الاسمَ مكانُه */
    private const LEAST = 0.003;

    /** والشكلُ العريضُ في نافذةٍ بين الهاتف والحاسوب: ما يسعه هناك لا يسعه هنا */
    private const BETWEEN = [620, 238];

    private const SIZES = ['wide' => [1080, 415], 'slim' => [330, 412]];

    /**
     * @param  list<array{key: string, label: string, value: string, open?: mixed}>  $items
     * @return array{tiles: list<array<string, mixed>>, left: list<array<string, mixed>>, total: string}|null
     */
    public static function of(array $items): ?array
    {
        $there = array_values(array_filter($items, fn (array $x) => BigDecimal::of($x['value'])->isPositive()));
        $left = array_values(array_filter($items, fn (array $x) => BigDecimal::of($x['value'])->isNegative()));
        if (count($there) < 2) return null;
        usort($there, fn (array $a, array $b) => BigDecimal::of($b['value'])->compareTo($a['value']) ?: strcmp($a['key'], $b['key']));
        $sum = fn (array $rows) => array_reduce($rows, fn (BigDecimal $c, array $x) => $c->plus($x['value']), BigDecimal::zero());
        if (count($there) > self::SHOWN + 1) {
            $rest = array_slice($there, self::SHOWN);
            $there = [...array_slice($there, 0, self::SHOWN), ['key' => 'other', 'label' => 'غير ذلك (' . count($rest) . ')', 'value' => (string) $sum($rest), 'open' => null, 'rest' => true]];
        }
        $total = $sum($there);
        // للرسم وحدَه. وأصغرُ مربّعٍ يبقى مرئيّاً يُوقف عليه
        $areas = array_map(fn (array $x) => max((float) $x['value'], (float) (string) $total * self::LEAST), $there);
        $at = array_map(fn (float $shape) => self::squares($areas, $shape), self::SHAPES);
        $tiles = [];
        foreach ($there as $i => $x) {
            $small = BigDecimal::of($x['value'])->multipliedBy(100)->dividedBy($total, 1, RoundingMode::HalfUp)->isZero();
            $share = $small ? 'أقلُّ من 0.1' : Percent::of(BigDecimal::of($x['value']), $total);
            $short = ShortAmount::text($x['value'], BigDecimal::of($x['value'])->getScale());
            $tiles[] = ['share' => $share, 'step' => max(1, (int) ceil(5 * sqrt($areas[$i] / max($areas)))), 'rest' => $x['rest'] ?? false,
                'short' => $short, 'between' => self::room($at['wide'][$i], $x['label'], [$short, $share . '٪'], self::BETWEEN)]
                + array_combine(array_keys(self::SHAPES), array_map(fn (array $boxes, array $size) => $boxes[$i] + ['room' => self::room($boxes[$i], $x['label'], [$short, $share . '٪'], $size)], $at, self::SIZES)) + $x;
        }

        return ['tiles' => $tiles, 'left' => $left, 'total' => (string) $total];
    }

    /**
     * أيسع البلاطُ اسمَه ومبلغَه، أم اسمَه، أم لا شيء؟ كلمةٌ لا تُقطع، واسمٌ لا يُبتر. وما لا يسعه يُقرأ عند المرور وفي الجدول.
     *
     * @param  array{x: float, y: float, w: float, h: float}  $b
     * @param  array{0: string, 1: string}  $says  المبلغُ وحصّتُه: كلٌّ منهما لا يُقطع، ويقعان في سطرٍ أو سطرين
     * @param  array{0: int, 1: int}  $size
     */
    private static function room(array $b, string $label, array $says, array $size): string
    {
        [$wide, $tall] = [$b['w'] * $size[0] / 100 - 28, $b['h'] * $size[1] / 100 - 20];
        $long = fn (string $x) => mb_strlen((string) preg_replace('/\p{Mn}+/u', '', $x)) * 8.6;
        if ($wide < max(array_map($long, explode(' ', $label)))) return 'none';
        $lines = (int) ceil($long($label) * 1.15 / $wide) * 22;

        $under = $long($says[0]) + $long($says[1]) + 6 <= $wide ? 26 : 50;

        return $tall >= $lines + $under && $wide >= max(array_map($long, $says)) ? 'full' : ($tall >= $lines ? 'name' : 'none');
    }

    /** @param non-empty-list<float> $areas من الأكبر @return list<array{x: float, y: float, w: float, h: float}> مئويّة */
    private static function squares(array $areas, float $shape): array
    {
        $scale = $shape / array_sum($areas);
        $rest = array_map(fn (float $a) => $a * $scale, $areas);
        [$x, $y, $wide, $tall] = [0.0, 0.0, $shape, 1.0];
        $worst = function (array $row, float $side): float {
            $sum = array_sum($row);

            return max($side * $side * max($row) / ($sum * $sum), $sum * $sum / ($side * $side * max(min($row), 1e-12)));
        };
        $out = [];
        while ($rest !== []) {
            $side = max(min($wide, $tall), 1e-9);
            $row = [array_shift($rest)];
            while ($rest !== [] && $worst([...$row, $rest[0]], $side) <= $worst($row, $side)) $row[] = array_shift($rest);
            $depth = array_sum($row) / $side;
            $along = 0.0;
            foreach ($row as $a) {
                $len = $a / max($depth, 1e-12);
                $box = $wide >= $tall ? [$x, $y + $along, $depth, $len] : [$x + $along, $y, $len, $depth];
                $out[] = ['x' => round($box[0] * 100 / $shape, 2), 'y' => round($box[1] * 100, 2), 'w' => round($box[2] * 100 / $shape, 2), 'h' => round($box[3] * 100, 2)];
                $along += $len;
            }
            if ($wide >= $tall) {
                $x += $depth;
                $wide -= $depth;
            } else {
                $y += $depth;
                $tall -= $depth;
            }
        }

        return $out;
    }
}
