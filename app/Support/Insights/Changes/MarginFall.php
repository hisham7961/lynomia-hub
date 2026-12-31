<?php

namespace App\Support\Insights\Changes;

use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **هامشُ الربح الإجماليّ نزل** — ما بقي من كلِّ مئةٍ من إيراد الدفاتر بعد تكلفة ما بيع، شهرٌ كاملٌ مقابل الذي قبله.
 * والرقمان من قائمة الدخل نفسِها (`Statements::profit`)، فلا هامشَ هنا غيرُ ما فيها.
 *
 * شهرٌ بلا تكلفةٍ مرحّلةٍ لا هامشَ له، ولا يُقال إنه بخير. والسببُ لا يُخمَّن: القائمةُ لا تقول أسعرٌ نزل أم كلفةٌ ارتفعت.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Insights/Detectors/MarginCompression.php
 */
final class MarginFall
{
    public static function points(): int
    {
        return max(1, min(100, (int) setting('changes.margin_points', '2')));
    }

    public static function rule(): string
    {
        return 'الربحُ الإجماليُّ من كلِّ مئةٍ من إيراد الدفاتر، في آخر شهرٍ استقرّت قيودُه مقابل الذي قبله. يُلاحظ إذا نزل ' . Counted::after(self::points(), 'point') . ' أو أكثر.';
    }

    public static function read(ChangeScope $s): ChangeAnswer
    {
        $b = $s->books();
        $month = ChangeScope::settledMonth();
        $w = $b->during('books', $month, DateRange::PREVIOUS);
        if ($w->stop !== null) return ChangeAnswer::unavailable($w->stop, $w->detail, $month);
        $before = $w->before;
        if (! $w->whole) return ChangeAnswer::unknown('لم يكتمل استيرادُ الشهر بعد', $month, $before, $w->notes);
        if ($before === null || $w->beforeStop !== null) return ChangeAnswer::unknown($w->beforeStop ?? 'لا شهرَ قبله يُقارن به', $month, $before, $w->notes);

        $p = Statements::profit($b, $month);
        $now = $p['figures'];
        $was = $now['previous'] ?? null;
        $notes = [...$p['notes'], ...array_column($p['gaps'], 'text')];
        if ($now === null || $now['gross'] === null) return ChangeAnswer::unknown(Unavailable::text(Unavailable::NO_COST), $month, $before, $notes);
        if ($was === null || $was['gross'] === null) return ChangeAnswer::unknown('لا تكلفةَ مبيعاتٍ مرحّلةً في الشهر الذي قبله، فلا هامشَ يُقارن به', $month, $before, $notes);
        [$pct, $pctWas] = [self::share($now), self::share($was)];
        if ($pct === null || $pctWas === null) return ChangeAnswer::unknown('لا إيرادَ في أحد الشهرين يُنسب إليه الهامش', $month, $before, $notes);

        $fall = $pctWas->minus($pct);
        $judged = $w->held === 0 && $p['gaps'] === [];
        if ($fall->isLessThan(self::points())) return ChangeAnswer::found([], $month, $before, $notes, $judged);

        // ما كان يزيد من الربح لو بقي الهامشُ على حاله، بإيراد هذا الشهر
        $cost = $fall->multipliedBy($now['income'])->dividedBy(100, 6, RoundingMode::HalfUp);
        $money = fn (string $label, string $v) => ['label' => $label, 'type' => 'money', 'value' => $v, 'currency' => $b->currency];

        return ChangeAnswer::found([new Change('margin', substr($month->from(), 0, 7), "نزل هامشُ الربح الإجماليّ في دفاتر {$s->name()} {$fall} نقطة",
            "كان {$pctWas}% بين {$before->from()} و{$before->to()}، وصار {$pct}% بين {$month->from()} و{$month->to()}. لا تقول القائمةُ لماذا: قد يكون سعرَ بيعٍ نزل، أو كلفةً ارتفعت، أو أصنافاً أقلَّ ربحاً زاد بيعُها، أو تكلفةَ شهرٍ رُحّلت في غيره.",
            $pct->isNegative() || $fall->isGreaterThanOrEqualTo(3 * self::points()) ? 'high' : 'medium', $cost,
            [['label' => 'الهامش', 'type' => 'percent', 'value' => (string) $pct], ['label' => 'الهامش في الشهر الذي قبله', 'type' => 'percent', 'value' => (string) $pctWas],
                $money('الربح الإجماليّ', $now['gross']), $money('الربح الإجماليّ في الشهر الذي قبله', $was['gross']),
                $money('الإيراد في الدفاتر', $now['income']), $money('تكلفة المبيعات', (string) $now['cost_of_sales']), $money('ما نقص من الربح بهذا النزول', $b->text($cost))],
            Books::NAMES['profit'][0] . ' من دفاتر أودو المستوردة', $month, $before,
            route('companybooks.statement', ['kind' => 'profit', 'company' => $s->companyId, 'period' => 'custom', 'from' => $month->from(), 'to' => $month->to()], false), 'قائمة الدخل')], $month, $before, $notes, $judged);
    }

    /** @param array<string, ?string> $f */
    private static function share(array $f): ?BigDecimal
    {
        $income = BigDecimal::of((string) $f['income']);

        return $income->isPositive() ? BigDecimal::of((string) $f['gross'])->multipliedBy(100)->dividedBy($income, 1, RoundingMode::HalfUp) : null;
    }
}
