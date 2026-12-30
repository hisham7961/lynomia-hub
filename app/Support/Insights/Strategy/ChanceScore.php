<?php

namespace App\Support\Insights\Strategy;

use App\Models\Idea;
use App\Models\Strategy\OpportunityPaper;
use App\Models\User;
use App\Support\Insights\Decisions\Criteria;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Decisions\Score;
use App\Support\Insights\Decisions\Weights;
use Brick\Math\BigDecimal;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Chances/ChanceScore.php
 *
 * درجةُ الفرصة من ١٠٠: تقديرُ صاحبها من `ideas`، وما تقوله ورقةُ جدواها، ودليلُها. ما لم يُكتب مجهولٌ يُنقص
 * المعروفَ ولا يصير صفراً، وتحت أقلِّه لا درجة. والأوزانُ نسخٌ يعتمدها شخصٌ ثانٍ (`Weights`).
 */
final class ChanceScore
{
    public const MODEL = 'ideas.opportunity';

    /** التقديرُ وحدَه ٤٥، فلا يكفي بلا ورقةٍ ودليل */
    public const WEIGHTS = ['impact' => '20', 'confidence' => '10', 'ease' => '15', 'money' => '20', 'goals' => '10', 'evidence' => '15', 'risk' => '10'];

    public const LABELS = ['impact' => 'الأثر', 'confidence' => 'الثقة', 'ease' => 'السهولة', 'money' => 'المال', 'goals' => 'الأهداف', 'evidence' => 'الدليل', 'risk' => 'الخطر'];

    private const EVIDENCE = [Evidence::HIGH => '100', Evidence::MEDIUM => '67', Evidence::LOW => '33', Evidence::UNKNOWN => null];

    /**
     * @param  array{level: string, because: string}  $strength
     * @param  array{weights: array<string, string>, least: string, version: int}  $by
     * @return array{score: ?string, coverage: string, least: string, version: int, parts: array<string, array{label: string, weight: string, value: ?string, adds: ?string, why: string}>, missing: list<string>}
     */
    public static function of(User $u, Idea $i, ?OpportunityPaper $paper, array $strength, array $by, bool $inPlan): array
    {
        $marks = ['impact' => self::said($u, $i, 'impact'), 'confidence' => self::said($u, $i, 'confidence'), 'ease' => self::said($u, $i, 'ease'),
            'money' => self::money($paper, PlanAccess::seesMoney($u)), 'goals' => self::goals($paper, $inPlan),
            'evidence' => [self::EVIDENCE[$strength['level']], $strength['because']], 'risk' => self::risk($paper)];
        $s = Score::weigh($by['weights'], $by['least'], array_map(fn ($m) => $m[0], $marks));
        $parts = [];
        foreach (self::LABELS as $k => $label) $parts[$k] = ['label' => $label, 'why' => $marks[$k][1]] + $s->parts[$k];

        return ['score' => $s->value, 'coverage' => (string) PlanStanding::plain($s->coverage), 'least' => (string) PlanStanding::plain($by['least']), 'version' => $by['version'], 'parts' => $parts,
            'missing' => array_values(array_column(array_filter($parts, fn ($p) => $p['value'] === null && BigDecimal::of($p['weight'])->isPositive()), 'label'))];
    }

    /** تقديرُ صاحب الفكرة من ١ إلى ١٠ @return array{0: ?string, 1: string} */
    private static function said(User $u, Idea $i, string $f): array
    {
        if (hub_field_mode($u, 'ideas', $f) === 'hide') return [null, 'محجوبٌ عن دورك'];
        $n = $i->getAttribute($f);

        return $n === null || $n < 1 || $n > 10 ? [null, 'لم يُقدَّر'] : [(string) ($n * 10), "قُدّر {$n} من 10"];
    }

    /** أقلُّ ما يدرّه على أكثر ما يكلّفه @return array{0: ?string, 1: string} */
    private static function money(?OpportunityPaper $p, bool $sees): array
    {
        if ($p === null) return [null, 'بلا ورقة جدوى'];
        if ($p->gain_low === null || $p->cost_high === null) return [null, 'لم يُقدَّر ما يدرّه وما يكلّفه'];
        [$gain, $cost] = [BigDecimal::of($p->gain_low), BigDecimal::of($p->cost_high)];
        [$v, $why] = match (true) {
            $gain->isZero() => ['0', 'لا يدرّ شيئاً في أقلِّ تقدير'],
            $gain->isLessThan($cost) => ['0', 'لا يغطي كلفتَه في أقلِّ تقدير'],
            $gain->isGreaterThanOrEqualTo($cost->multipliedBy(3)) => ['100', 'يغطي كلفتَه ثلاث مرات على الأقل'],
            $gain->isGreaterThanOrEqualTo($cost->multipliedBy(2)) => ['80', 'يغطي كلفتَه مرتين على الأقل'],
            default => ['50', 'يغطي كلفتَه ولا يبلغ ضعفَها'],
        };

        return [$v, $sees ? $why : 'من أرقامٍ محجوبةٍ عن دورك'];
    }

    /** @return array{0: ?string, 1: string} */
    private static function goals(?OpportunityPaper $p, bool $inPlan): array
    {
        return match (true) {
            $p === null => [null, 'بلا ورقة جدوى'],
            $p->serves === 'none' => ['0', 'لا يخدم هدفاً'],
            $p->serves === 'goal' => $inPlan ? ['100', 'يخدم هدفاً في الخطة النافذة'] : ['50', 'يخدم هدفاً ليس في الخطة النافذة'],
            default => [null, 'لم يُذكر أيَّ هدفٍ يخدم'],
        };
    }

    /** @return array{0: ?string, 1: string} */
    private static function risk(?OpportunityPaper $p): array
    {
        if ($p === null) return [null, 'بلا ورقة جدوى'];
        if (blank($p->risk) || ! isset(Criteria::GRADES[$p->risk_likelihood], Criteria::GRADES[$p->risk_effect])) return [null, 'لم يُكتب خطر، وهذا لا يعني أنه لا خطر'];
        $at = array_flip(array_keys(Criteria::GRADES));
        $sum = $at[$p->risk_likelihood] + $at[$p->risk_effect];

        return $sum >= 3 ? ['10', 'أشدُّ المخاطر كبير'] : ($sum === 2 ? ['50', 'أشدُّ المخاطر متوسط'] : ['90', 'أشدُّ المخاطر بسيط']);
    }
}
