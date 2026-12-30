<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Insights\Duties\PlanBook;

/** **«هل نقدر أن نتعافى؟»** — خططُ الاستمرارية وتمارينُها من `PlanBook` نفسِه */
final class RecoveryPlansTool implements AskTool
{
    private const NOTE = '`recovery_target_hours` هدفٌ كتبته الشركة لا زمنٌ مقيس؛ والمقيسُ `last_took_minutes` من آخر تمرين. خطّةٌ لم تُتمرَّن لا يُقال إنّها تعمل. ونصُّ «ما كُشف» في صفحة الخطّة.';

    public function key(): string
    {
        return 'hub_recovery_plans';
    }

    public function modules(): array
    {
        return ['policies'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return PlanBook::companies($u) === [] ? null : ['description' => 'خططُ استمرارية الأعمال لشركة: ما تغطّيه وزمنُ التعافي المستهدف وآخرُ تمرينٍ ونتيجتُه وما تأخّر تمرينُه. **استعملها لكلِّ سؤالٍ عن التعافي أو خطط الطوارئ.**',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(PlanBook::companies($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $all = PlanBook::forReader($u, $c->id);
        $rows = array_map(fn (array $p) => ['plan' => $p['title'], 'covers' => $p['covers'], 'state' => PlanBook::STATES[$p['state']], 'recovery_target_hours' => $p['rto_hours'], 'next_exercise' => $p['due'], 'last_exercise' => $p['last']['day'] ?? null,
            'last_result' => $p['last']['outcome_label'] ?? null, 'last_took_minutes' => $p['last']['took_minutes'] ?? null, 'slower_dependencies' => $p['slower']], array_slice($all, 0, AskPolicy::MAX_ROWS_PER_TOOL));
        $n = array_count_values(array_column($all, 'state'));
        $measured = [];
        foreach (PlanBook::STATES as $k => $label) $measured[] = new MeasuredValue('عددُ الخطط: ' . $label, (string) ($n[$k] ?? 0), 'count', null, route('compliance.board', ['company' => $c->id, 'tab' => 'plans']), $label, null, today()->toDateString());
        $more = count($all) - count($rows);

        return AskToolResult::ok($rows, $measured, [], implode(' ', array_filter(['الشركة: ' . $c->name . '.', $all === [] ? 'لا خطّةَ استمراريةٍ مسجَّلةٌ لها.' : null, $more > 0 ? "وبقي {$more} غيرَ معروض." : null, self::NOTE])), $more > 0, ['companies' => [$c->id]]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && array_diff($ids, PlanBook::companies($u)) === [];
    }
}
