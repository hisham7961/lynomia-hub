<?php

namespace App\Support\Insights\Duties;

use App\Models\User;
use App\Support\Insights\Commerce\CaseFollowUp;
use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Platform\Counted;

/** مهمّةٌ واحدةٌ لخطط الشركة التي لم تُتمرَّن في مدّتها أو لم ينجح تمرينُها، بقرار إنسان */
class PlanFollowUp extends CaseFollowUp
{
    public function watch(): CaseWatch
    {
        return new PlanWatch();
    }

    protected function remedy(): string
    {
        return 'continuity';
    }

    protected function words(string $companyId, array $cases): ?array
    {
        return $cases === [] ? null : ['title' => 'تمرينُ خطط الاستمرارية في ' . self::company($companyId),
            'body' => 'تحتاج عملاً: ' . Counted::of(count($cases), 'plan') . ".\n\nتُتمرَّن الخطّة ثم تُسجَّل نتيجتُها وما كشفته في صفحتها."];
    }

    protected function seen(User $u, string $companyId): array
    {
        return array_values(array_map(fn (array $p) => $p['key'] . ':' . $p['state'], array_filter(PlanBook::forReader($u, $companyId), fn (array $p) => in_array($p['state'], ['late', 'failed'], true))));
    }

    protected function about(string $companyId, array $new): array
    {
        return (new PlanWatch())->every($companyId);
    }

    protected function screen(string $companyId, bool $absolute = true): string
    {
        return route('compliance.board', ['company' => $companyId, 'tab' => 'plans'], $absolute);
    }

    public function mayDecide(?User $u, string $companyId): bool
    {
        return $u !== null && hub_can($u, 'tasks', 'a') && ! hub_needs_approval($u, 'tasks', 'a') && PlanBook::companies($u, [$companyId]) !== [];
    }
}
