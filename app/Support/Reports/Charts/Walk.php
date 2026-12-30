<?php

namespace App\Support\Reports\Charts;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * **خطواتٌ تمشي من رقمٍ إلى رقم** — رسمُ «ما الذي أكل الإيراد» والجسرِ بين رقمين.
 *
 * المجموعُ (`total`) يقف على الصفر بقيمته كما قاسها الدفتر، ولا يُصحَّح ليوافق الخطوات. والزيادةُ (`up`) والنقصُ (`down`)
 * يقفان حيث انتهى ما قبلهما. وما لا يُعرف مقدارُه (`unknown`) بلا عمود، وما عُرف مقدارُه وجُهل سببُه (`gap`) عمودٌ متقطّع.
 * والحكمُ بالمطابقة هنا بحسابٍ تامّ، لا في الرسم.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/lib/waterfall.js (`walk` · `reconciles`)
 */
final class Walk
{
    /**
     * @param  list<array{key: string, label: string, kind: string, value: ?string, note?: ?string, open?: ?array<string, string>}>  $steps  القيمةُ بإشارتها، والمجموعُ كما هو
     * @param  callable(BigDecimal): string  $said  الفرقُ بكلمات
     * @return array<string, mixed>
     */
    public static function of(string $key, string $question, array $steps, callable $said): array
    {
        $run = BigDecimal::zero();
        $out = [];
        $lost = null;
        $explained = true;
        foreach ($steps as $s) {
            $v = $s['value'] === null ? null : BigDecimal::of($s['value']);
            if ($v === null) {
                $out[] = ['from' => null, 'to' => null] + $s;
                continue;
            }
            if ($s['kind'] === 'total') {
                if ($out !== [] && ! $v->isEqualTo($run)) $lost = $v->minus($run);
                $run = $v;
                $out[] = ['from' => '0', 'to' => (string) $v] + $s;
                continue;
            }
            if ($s['kind'] === 'gap') $explained = false;
            $from = $run;
            $run = $run->plus($v);
            $out[] = ['from' => (string) $from, 'to' => (string) $run] + $s;
        }

        return ['type' => 'walk', 'key' => $key, 'question' => $question, 'steps' => array_map(fn (array $s) => $s + ['note' => null, 'open' => null], $out),
            'verdict' => ['agrees' => $lost === null && $explained, 'difference' => $lost === null ? null : (string) $lost, 'text' => match (true) {
                $lost !== null => 'الخطواتُ لا تبلغ رقمَ النهاية، والفرقُ ' . $said($lost) . '.',
                ! $explained => 'يبلغ رقمَ النهاية بجزءٍ لا يُعرف سببُه، وهو المتقطّع.',
                default => 'الخطواتُ تبلغ رقمَ النهاية تماماً.',
            }]];
    }

    /**
     * مواضعُ الأعمدة مئويّةً من أصغر رقمٍ إلى أكبره، والصفرُ فيها.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array{zero: string, bars: list<?array{x: string, w: string, end: string}>}  و`end` حيث تنتهي الخطوةُ فتبدأ التي بعدها
     */
    public static function place(array $steps): array
    {
        $min = $max = BigDecimal::zero();
        foreach ($steps as $s) {
            foreach (['from', 'to'] as $k) {
                if ($s[$k] === null) continue;
                $v = BigDecimal::of($s[$k]);
                if ($v->isLessThan($min)) $min = $v;
                if ($v->isGreaterThan($max)) $max = $v;
            }
        }
        $span = $max->minus($min);
        $at = fn (BigDecimal $v) => $span->isZero() ? BigDecimal::zero() : $v->minus($min)->multipliedBy(100)->dividedBy($span, 3, RoundingMode::HalfUp);

        return ['zero' => (string) $at(BigDecimal::zero()), 'bars' => array_map(function (array $s) use ($at) {
            if ($s['from'] === null) return null;
            [$a, $b] = [$at(BigDecimal::of($s['from'])), $at(BigDecimal::of($s['to']))];
            [$lo, $hi] = $a->isLessThan($b) ? [$a, $b] : [$b, $a];

            return ['x' => (string) $lo, 'w' => (string) $hi->minus($lo), 'end' => (string) $b];
        }, $steps)];
    }

    /**
     * عمودٌ لكلِّ سطرٍ من قائمةٍ بنسبته إلى أكبرها مقداراً — القائمةُ المرسومة.
     *
     * @param  array<array-key, ?string>  $values
     * @return array<array-key, ?string> المئويّة، وnull لما لا قيمةَ له
     */
    public static function share(array $values): array
    {
        $max = BigDecimal::zero();
        foreach ($values as $v) if ($v !== null && BigDecimal::of($v)->abs()->isGreaterThan($max)) $max = BigDecimal::of($v)->abs();

        return array_map(fn (?string $v) => $v === null || $max->isZero() ? null : (string) BigDecimal::of($v)->abs()->multipliedBy(100)->dividedBy($max, 2, RoundingMode::HalfUp), $values);
    }
}
