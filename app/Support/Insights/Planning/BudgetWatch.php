<?php

namespace App\Support\Insights\Planning;

use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Planning\Basis;
use App\Support\Metrics\Planning\BudgetPlan;
use App\Support\Metrics\Planning\BudgetReading;
use App\Support\Metrics\Planning\Track;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;

/**
 * **موازنةُ مصروفٍ تجاوزها ما صُرف، أو يُتوقع أن تُتجاوز قبل نهاية السنة.** تنبيهٌ واحدٌ للشركة، بنسبةٍ لا بمبلغ.
 *
 * وإغلاقُ الموازنة لا يُسكته: يصير تنبيهاً آخرَ يقول إنها أُغلقت ومن أغلقها.
 */
final class BudgetWatch extends CaseWatch
{
    public const CASE = 'expense';

    /** زاد المصروفُ على موازنةٍ مغلقة */
    public const CLOSED = 'closed';

    public static function threshold(): int
    {
        return max(0, min(100, (int) setting('planning.budget_over_pct', '5')));
    }

    public function feature(): string
    {
        return Outlook::BUDGETS;
    }

    public function domain(): string
    {
        return 'budget_ahead';
    }

    public function kind(): string
    {
        return 'budget_followup';
    }

    public function module(): string
    {
        return 'budgets';
    }

    protected function followUp(): CaseFollowUp
    {
        return new BudgetFollowUp();
    }

    protected function linked(string $companyId): bool
    {
        return MirrorScope::areaForCompany(Books::AREA, $companyId)->isNotEmpty();
    }

    protected function cases(string $companyId): ?array
    {
        $none = ['raise' => [], 'hold' => [], 'still' => []];
        $year = BudgetPlan::yearOf(Track::yesterday());
        $b = BudgetPlan::find($companyId, Basis::EXPENSE, $year);
        if ($b === null || BudgetPlan::inForce($b) === []) return $none;
        $t = Track::forCompany($companyId, Basis::EXPENSE);
        if (! $t->isOk() || ! $t->whole) return null;
        $r = BudgetReading::of($t, $b, $year, CompanyFeatures::on(Outlook::FORECAST, $companyId));
        if ($r['plan'] === null || $r['left'] === null) return null;   // عملةٌ أخرى أو شهرٌ مجهول
        $plan = BigDecimal::of($r['plan']);
        $spent = BigDecimal::of($r['left']['done']);
        $year_end = $r['year_end']['expected'] ?? null;
        $name = BudgetFollowUp::named($companyId);
        $shut = $r['closed'];
        $case = $shut === null ? self::CASE : self::CLOSED;
        $tell = fn (string $title, string $body) => [$case => ['title' => $title, 'subject' => $name, 'fields' => ['amount'], 'link' => route('companyoutlook.index', ['company' => $companyId, 'basis' => Basis::EXPENSE, 'part' => 'budget'], false), 'body' => $body]];
        if ($spent->isGreaterThan($plan)) {
            return ['raise' => $shut === null ? $tell("تجاوز مصروفُ {$name} موازنةَ السنة", "ما صُرف في الدفاتر حتى {$r['as_of']} زاد على موازنة السنة كلِّها.")
                : $tell("موازنةُ مصروف {$name} مغلقة، وما صُرف زاد عليها", "{$shut}. والدفاترُ مقروءةٌ حتى {$r['as_of']}."), 'hold' => [$case], 'still' => [$case]];
        }
        // بلا توقعٍ (القدرةُ مطفأةٌ أو التاريخُ قصير) الحكمُ لما صُرف وحدَه، وهو دون الموازنة
        if ($year_end === null || ! BigDecimal::of($year_end)->isGreaterThan($plan)) return $none;
        // والمغلقةُ لا يُتوقع لها جديد، إلا ما نُبّه عليه قبل إغلاقها
        if ($shut !== null && $this->open($companyId) === []) return $none;
        $by = self::threshold();
        $over = BigDecimal::of($year_end)->multipliedBy(100)->isGreaterThanOrEqualTo($plan->multipliedBy(100 + $by));

        return ['raise' => $over ? $tell($shut === null ? "يُتوقع أن يتجاوز مصروفُ {$name} موازنةَ السنة" : "موازنةُ مصروف {$name} مغلقة، ويُتوقع أن يزيد عليها المصروف",
            ($shut === null ? '' : $shut . '. ') . 'إن استمرّ المصروفُ كما نتوقعه زاد في نهاية السنة على موازنتها' . ($by > 0 ? " بـ{$by}% أو أكثر" : '') . ". {$r['forecast']['basis']}.") : [], 'hold' => [$case], 'still' => [$case]];
    }
}
