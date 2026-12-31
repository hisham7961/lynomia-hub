<?php

namespace App\Support\Money;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;

/**
 * **المبلغُ المختصر**: ألف ومليون ومليار، بخانتين على الأكثر. للبطاقات ومحاور الرسوم وحدَها؛
 * والجدولُ والكشفُ والمستندُ والملفُّ المصدَّر يكتب المبلغَ كاملاً.
 *
 * - دون عشرة آلافٍ يُكتب كاملاً بمنازل عملته: لا يقصر بالاختصار.
 * - ما سقطت منه خانةٌ يسبقه «نحو». فلا تُقرأ 1,999,999 مليونين تامّين، ولا يصير ما دون المليون مليوناً بلا قول.
 * - يُقرَّب لمنازل العملة أوّلاً كما يُكتب المبلغُ الكامل، ثم يُختصر، فلا يختلف الاثنان.
 *
 * والقاعدةُ نفسُها في `public/js/lds.js` (`shortParts`) وفي تطبيق الجوال، والحالاتُ واحدة:
 * `tests/Fixtures/money/short-amounts.json`.
 *
 * الأصل: premier-dash bcbd06372 mobile/lib/core/money.dart (`compact`)
 */
final class ShortAmount
{
    /** ما دونها يُكتب كاملاً */
    public const FROM = 10_000;

    public const ABOUT = 'نحو';

    private const UNITS = [['1000000000', 'مليار'], ['1000000', 'مليون'], ['1000', 'ألف']];

    /** @return array{about: bool, number: string, unit: string} الرقمُ بإشارته وحدَه، فيُعزل اتجاهُه عن الكلمة */
    public static function parts(BigDecimal|string|int $amount, int $places, bool $signed = false): array
    {
        $exact = BigDecimal::of($amount)->toScale($places, RoundingMode::HalfUp);
        $size = $exact->abs();
        if ($size->isLessThan(self::FROM)) return ['about' => false, 'number' => Money::group((string) $exact, $signed), 'unit' => ''];

        foreach (self::UNITS as $i => [$one, $unit]) {
            if ($size->isLessThan($one)) continue;
            $short = $size->dividedBy($one, 2, RoundingMode::HalfUp);
            // 999,999 ألفُ ألفٍ بعد التقريب: تُكتب بالوحدة التي بلغتها، ومعها «نحو»
            if ($i > 0 && $short->isGreaterThanOrEqualTo(1000)) [$one, $unit, $short] = [...self::UNITS[$i - 1], $size->dividedBy(self::UNITS[$i - 1][0], 2, RoundingMode::HalfUp)];
            $text = (string) ($exact->isNegative() ? $short->negated() : $short)->strippedOfTrailingZeros();

            return ['about' => ! $short->multipliedBy(BigInteger::of($one))->isEqualTo($size), 'number' => Money::group($text, $signed), 'unit' => $unit];
        }

        throw new \LogicException('مبلغٌ بلا وحدة');
    }

    /** نصّاً بلا عملة */
    public static function text(BigDecimal|string|int $amount, int $places, bool $signed = false): string
    {
        $p = self::parts($amount, $places, $signed);

        return ($p['about'] ? self::ABOUT . ' ' : '') . $p['number'] . ($p['unit'] === '' ? '' : ' ' . $p['unit']);
    }

    /** علامةُ المحور: لا أصفارَ بعد الفاصلة، والرقمُ معزولُ الاتجاه بمحارفه لأنّ نصَّ الرسم لا يحمل `bdi` */
    public static function tick(BigDecimal|string|int $at): string
    {
        $p = self::parts(BigDecimal::of($at)->strippedOfTrailingZeros(), max(0, BigDecimal::of($at)->strippedOfTrailingZeros()->getScale()));

        return ($p['about'] ? self::ABOUT . ' ' : '') . "\u{2066}{$p['number']}\u{2069}" . ($p['unit'] === '' ? '' : ' ' . $p['unit']);
    }
}
