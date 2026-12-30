<?php

namespace App\Support\Insights\Decisions;

use App\Models\DecisionOption;
use Brick\Math\BigDecimal;
use Brick\Math\BigRational;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Board/Criteria.php
 *
 * ما يساويه كلُّ خيارٍ على كلِّ معيار من ٠ إلى ١٠٠. الخمسون «ترك الأمور كما هي»، وما لم يُكتب
 * مجهولٌ ولا يصير خمسين. والمعنى يُقال هنا وحدَه، فلا رصيدَ يُكتب باليد.
 */
final class Criteria
{
    public const WEIGHTS = ['money' => '25', 'cash' => '15', 'law' => '15', 'goals' => '15', 'ability' => '10', 'reaction' => '10', 'risk' => '10'];

    public const LABELS = ['money' => 'المال', 'cash' => 'النقد', 'law' => 'القانون', 'goals' => 'الأهداف',
        'ability' => 'القدرة', 'reaction' => 'السوق', 'risk' => 'الخطر'];

    public const AS_IT_IS = '50';

    /** ما يقوله كاتبُ الخيار، وقيمتُه ووصفُه. `null` قيمةٌ مجهولة قيلت صراحةً */
    public const STATED = [
        'law' => ['clear' => ['50', 'لا يمنعه القانون'], 'conditions' => ['35', 'يسمح به بشروط'],
            'open' => [null, 'لم يُحسم بعد'], 'blocked' => ['0', 'القانون يمنعه']],
        'goals' => ['serves' => ['100', 'يخدم أهدافنا'], 'partly' => ['75', 'يخدم بعضها'], 'none' => ['50', 'لا يخدم هدفاً']],
        'ability' => ['enough' => ['50', 'نستطيع تنفيذه'], 'tight' => ['25', 'بصعوبة'], 'not_enough' => ['0', 'لا نستطيع بوضعنا الحالي']],
        'reaction' => ['none' => ['50', 'لا رد فعل متوقعاً'], 'mild' => ['40', 'رد فعل خفيف'], 'strong' => ['15', 'رد فعل قوي']],
    ];

    public const GRADES = ['low' => 'منخفض', 'medium' => 'متوسط', 'high' => 'كبير'];

    /** @return array<string, array{value: ?string, why: string, blocks: bool}> */
    public static function marks(DecisionOption $o, ?string $available): array
    {
        if ($o->is_nothing) {
            return array_map(fn () => self::mark(self::AS_IT_IS, 'يبقى كل شيء كما هو'), self::WEIGHTS);
        }

        return ['money' => self::money($o), 'cash' => self::cash($o, $available), 'law' => self::stated('law', $o->law),
            'goals' => self::stated('goals', $o->goals), 'ability' => self::stated('ability', $o->ability),
            'reaction' => self::stated('reaction', $o->reaction), 'risk' => self::risk($o)];
    }

    /** ما يمنع خياراً مهما بلغ رصيدُه @param array<string, array{why: string, blocks: bool}> $marks */
    public static function blockers(array $marks): array
    {
        return array_values(array_map(fn ($m) => $m['why'], array_filter($marks, fn ($m) => $m['blocks'])));
    }

    private static function money(DecisionOption $o): array
    {
        if ($o->gain === null) return self::mark(null, 'لم يُحسب ما يدرّه');
        $gain = BigDecimal::of($o->gain);
        if ($gain->isNegative()) return self::mark('10', 'يخسر في الحالة المرجّحة');
        if ($gain->isZero()) return self::mark(self::AS_IT_IS, 'لا يربح ولا يخسر');
        if ($o->worst === null) return self::mark('70', 'يربح، ولم تُحسب حالة سيئة');

        return BigDecimal::of($o->worst)->isNegative()
            ? self::mark('70', 'يربح في المرجّحة ويخسر في السيئة') : self::mark('100', 'يربح حتى في الحالة السيئة');
    }

    private static function cash(DecisionOption $o, ?string $available): array
    {
        if ($o->cash_need === null) return self::mark(null, 'لم يُحسب ما يحتاجه من نقد');
        $need = BigDecimal::of($o->cash_need);
        if (! $need->isPositive()) return self::mark(self::AS_IT_IS, 'لا يحتاج نقداً أكثر مما يجلبه');
        if ($available === null) return self::mark(null, 'النقد المتوفر غير مكتوب');

        $has = BigDecimal::of($available);
        if (! $has->isPositive() || $need->isGreaterThan($has)) return self::mark('0', 'النقد المتوفر أقل مما يحتاجه', true);
        $left = BigRational::of($has->minus($need))->dividedBy($has);

        return match (true) {
            $left->isGreaterThanOrEqualTo('1/2') => self::mark('40', 'يبقى نصف النقد على الأقل'),
            $left->isGreaterThanOrEqualTo('1/4') => self::mark('25', 'يبقى بين ربع النقد ونصفه'),
            default => self::mark('10', 'يبقى أقل من ربع النقد'),
        };
    }

    private static function stated(string $criterion, ?string $said): array
    {
        [$value, $why] = self::STATED[$criterion][$said ?? ''] ?? [null, 'لم يُذكر'];

        return self::mark($value, $why, $criterion === 'law' && $said === 'blocked');
    }

    /** أشدُّ خطرٍ كُتب: احتمالُه وأثرُه. وغيابُه مجهولٌ لا أمان */
    private static function risk(DecisionOption $o): array
    {
        if (blank($o->risk) || ! isset(self::GRADES[$o->risk_likelihood], self::GRADES[$o->risk_effect])) {
            return self::mark(null, 'لم يُكتب خطر، وهذا لا يعني أنه لا خطر');
        }
        $grade = array_flip(array_keys(self::GRADES));
        $sum = $grade[$o->risk_likelihood] + $grade[$o->risk_effect];

        return match (true) {
            $sum >= 3 => self::mark('10', 'أشد المخاطر كبير'),
            $sum === 2 => self::mark('30', 'أشد المخاطر متوسط'),
            default => self::mark('45', 'أشد المخاطر بسيط'),
        };
    }

    private static function mark(?string $value, string $why, bool $blocks = false): array
    {
        return ['value' => $value, 'why' => $why, 'blocks' => $blocks];
    }
}
