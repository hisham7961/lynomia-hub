<?php

namespace App\Support\Metrics\Commerce;

use App\Support\Metrics\Delta;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;

/**
 * **تصنيفُ ABC** — من يصنع أوّلَ ٨٠٪ من الرقم، ومن يصنع ما بعدها.
 *
 * ينتمي البندُ إلى الفئة التي وقفت عندها الحصّةُ التراكميّةُ **قبل** إضافته: فمن يعبر بها حدَّ ٨٠٪ داخلٌ في «أ»، وتبلغ «أ»
 * حدَّها بدل أن تقف دونه. والحصّةُ من المساهمة **الموجبة** وحدها؛ وما صافيه صفرٌ أو سالبٌ بلا فئةٍ ويُعدّ بسطره،
 * فمجموعُ الفئات كلِّها يساوي الرقم. والجمعُ والترتيبُ بالمبالغ التامّة، والتقريبُ لكلِّ رقمٍ حين يُكتب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Abc/{AbcThresholds,AbcEngine,AbcRanking}.php
 */
final readonly class AbcRanking
{
    public const CLASSES = ['A' => 'أ', 'B' => 'ب', 'C' => 'ج', '-' => 'بلا مساهمة'];

    /**
     * @param  array<string, array{class: string, rank: ?int, amount: string, share: ?string, cumulative: ?string}>  $entries  الأكبرُ أوّلاً
     * @param  array<string, array{count: int, amount: string, share: ?string}>  $classes
     */
    private function __construct(public array $entries, public array $classes, public string $total)
    {
    }

    /** @param array<string, Money> $amounts كلُّ البنود: التصنيفُ قبل القصّ دائماً @param array{0: int, 1: int} $limits */
    public static function of(array $amounts, string $currency, array $limits): self
    {
        uksort($amounts, fn ($a, $b) => $amounts[$b]->amount->compareTo($amounts[$a]->amount) ?: strcmp((string) $a, (string) $b));
        $total = $positive = $zero = Money::zero($currency);
        foreach ($amounts as $m) {
            $total = $total->plus($m);
            if ($m->amount->isPositive()) $positive = $positive->plus($m);
        }

        $entries = [];
        $sums = array_fill_keys(array_keys(self::CLASSES), [0, $zero]);
        $run = BigDecimal::zero();
        $rank = 0;
        foreach ($amounts as $key => $m) {
            $in = '-';
            if ($m->amount->isPositive()) {
                // المقارنةُ بالضرب لا بالقسمة: لا تقريبَ عند الحدّ
                $before = $run->multipliedBy(100);
                $in = $before->isLessThan($positive->amount->multipliedBy($limits[0])) ? 'A'
                    : ($before->isLessThan($positive->amount->multipliedBy($limits[0] + $limits[1])) ? 'B' : 'C');
                $run = $run->plus($m->amount);
            }
            $on = $in !== '-';
            $entries[(string) $key] = ['class' => $in, 'rank' => $on ? ++$rank : null, 'amount' => $m->toString(),
                'share' => $on ? Delta::percentOf($m->amount, $positive->amount, 1) : null, 'cumulative' => $on ? Delta::percentOf($run, $positive->amount, 1) : null];
            $sums[$in] = [$sums[$in][0] + 1, $sums[$in][1]->plus($m)];
        }

        $classes = [];
        foreach ($sums as $k => [$n, $m]) {
            $classes[$k] = ['count' => $n, 'amount' => $m->toString(), 'share' => $k === '-' ? null : Delta::percentOf($m->amount, $positive->amount, 1)];
        }

        return new self($entries, $classes, $total->toString());
    }
}
