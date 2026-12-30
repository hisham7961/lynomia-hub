<?php

namespace App\Support\Metrics\Commerce;

use Brick\Math\BigDecimal;

/**
 * **درجاتُ RFM وشرائحُها** — حداثةُ آخر أمر، وعددُ الأوامر، وقيمتُها: لكلٍّ درجةٌ من ١ إلى ٥ بأربعة حدودٍ معلنة،
 * ثم أوّلُ قاعدةٍ تنطبق تسمّي الشريحة. القواعدُ تغطّي الدرجاتِ كلَّها (١٢٥)، ويحرس ذلك اختبار.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Segmentation/{SegmentRules,RfmSettings}.php
 */
final class RfmRules
{
    /** @var array<string, array{label: string, says: string, r: array{int, int}, f: array{int, int}, m: array{int, int}}> بترتيب الفحص */
    public const SEGMENTS = [
        'champions' => ['label' => 'الأفضل', 'says' => 'اشتروا قريباً، ويشترون كثيراً، وينفقون الأكثر', 'r' => [4, 5], 'f' => [4, 5], 'm' => [4, 5]],
        'cannot_lose' => ['label' => 'لا يُحتمل فقدُهم', 'says' => 'كانوا من أفضل المشترين ولم يطلبوا منذ مدّةٍ طويلة', 'r' => [1, 2], 'f' => [4, 5], 'm' => [4, 5]],
        'loyal' => ['label' => 'الأوفياء', 'says' => 'يطلبون بانتظام، وآخرُ أمرٍ قريبٌ بما يكفي', 'r' => [3, 5], 'f' => [3, 5], 'm' => [1, 5]],
        'new' => ['label' => 'جدد', 'says' => 'أمرٌ واحدٌ في المدّة، وقريب', 'r' => [5, 5], 'f' => [1, 1], 'm' => [1, 5]],
        'big_spender' => ['label' => 'قليلو الأوامر كبارُها', 'says' => 'أوامرُ قليلةٌ كبيرة، وما زالوا نشطين', 'r' => [3, 5], 'f' => [1, 2], 'm' => [4, 5]],
        'potential' => ['label' => 'وفاءٌ محتمل', 'says' => 'طلبوا قريباً لكن ليس كثيراً بعد', 'r' => [4, 5], 'f' => [1, 2], 'm' => [1, 3]],
        'attention' => ['label' => 'يحتاجون متابعة', 'says' => 'آخرُ أمرٍ بدأ يتقادم، ولم تكن الأوامرُ كثيرة', 'r' => [3, 3], 'f' => [1, 2], 'm' => [1, 3]],
        'at_risk' => ['label' => 'معرَّضون للفقد', 'says' => 'كانوا يطلبون بانتظام، ولا شيءَ قريباً', 'r' => [1, 2], 'f' => [3, 5], 'm' => [1, 5]],
        'lost' => ['label' => 'مفقودون', 'says' => 'أمرٌ واحدٌ منذ مدّةٍ طويلة', 'r' => [1, 1], 'f' => [1, 1], 'm' => [1, 5]],
        'hibernating' => ['label' => 'خاملون', 'says' => 'أوامرُ قليلةٌ ولا شيءَ منها قريب', 'r' => [1, 2], 'f' => [1, 2], 'm' => [1, 5]],
    ];

    public static function match(int $r, int $f, int $m): string
    {
        $in = fn (int $v, array $range) => $v >= $range[0] && $v <= $range[1];
        foreach (self::SEGMENTS as $id => $s) if ($in($r, $s['r']) && $in($f, $s['f']) && $in($m, $s['m'])) return $id;

        throw new \LogicException("لا شريحةَ للدرجات {$r}/{$f}/{$m}");   // لا يُبلغ ما بقي الجدولُ شاملاً
    }

    /** أيّامٌ أقلُّ = درجةٌ أعلى @param list<string> $cuts */
    public static function recency(int $days, array $cuts): int
    {
        foreach ($cuts as $i => $c) if ($days <= (int) $c) return 5 - $i;

        return 1;
    }

    /** «فوق هذا الحدّ» درجةٌ أعلى: من بلغ الحدَّ تماماً دونه @param list<string|BigDecimal> $cuts */
    public static function ascending(BigDecimal|int $v, array $cuts): int
    {
        $score = 1;
        foreach ($cuts as $c) if (BigDecimal::of($v)->isGreaterThan($c)) $score++;

        return $score;
    }

    /** شرطُ الشريحة بأرقامه لا بدرجاته، كي تُقرأ على الشاشة @param array{days: list<string>, orders: list<string>, amounts: list<string>} $cuts */
    public static function condition(string $id, array $cuts, string $currency): string
    {
        $s = self::SEGMENTS[$id];
        $out = [];
        [$lo, $hi] = $s['r'];   // كلُّ قاعدةٍ تحدّ الحداثة
        $max = $lo === 1 ? null : $cuts['days'][5 - $lo];
        $min = $hi === 5 ? null : (int) $cuts['days'][4 - $hi] + 1;
        $out[] = 'آخرُ أمرٍ ' . ($min === null ? "قبل {$max} يوماً فأقلّ" : ($max === null ? "قبل {$min} يوماً فأكثر" : "قبل {$min} إلى {$max} يوماً"));
        foreach (['f' => ['orders', 'الأوامر', ''], 'm' => ['amounts', 'القيمة', ' ' . $currency]] as $k => [$of, $name, $unit]) {
            [$lo, $hi] = $s[$k];
            if ([$lo, $hi] === [1, 5]) continue;
            $above = $lo === 1 ? null : $cuts[$of][$lo - 2];
            $upto = $hi === 5 ? null : $cuts[$of][$hi - 1];
            $out[] = $name . ' ' . ($above === null ? "{$upto}{$unit} فأقلّ" : ($upto === null ? "أكثرُ من {$above}{$unit}" : "أكثرُ من {$above} وحتى {$upto}{$unit}"));
        }

        return implode('، ', $out);
    }
}
