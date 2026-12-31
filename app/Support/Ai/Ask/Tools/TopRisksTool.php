<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Insights\Duties\RiskBook;

/** **«ما أكبرُ المخاطر؟»** — المفتوحةُ بدرجتها وتعرّضها من `RiskBook` نفسِه */
final class TopRisksTool implements AskTool
{
    private const NOTE = 'الترتيبُ بالدرجة (الاحتمالُ في الأثر، من ١٦) كما قيّمها أصحابُها، لا بالمبلغ. `exposure` `null` تعني غيرَ معروفٍ لا صفراً. **لا تجمع مبلغين بعملتين** ولا تحوّل بينهما، ولا تُبدِ رأياً قانونيّاً.';

    public function key(): string
    {
        return 'hub_top_risks';
    }

    public function modules(): array
    {
        return ['issues'];
    }

    public function schema(User $u, array $catalog): ?array
    {
        return RiskBook::companies($u) === [] ? null : ['description' => 'مخاطرُ شركةٍ المفتوحةُ من الأعلى درجةً: الاحتمالُ والأثرُ والتعرّضُ بعملته وضوابطُها وما ينقصها. **استعملها لكلِّ سؤالٍ عن أكبر المخاطر أو التعرّض.**',
            'properties' => ['company' => ['type' => 'string', 'description' => 'اسمُ الشركة إن تعدّدت؛ وبلا اسمٍ تعود القائمة']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $c = CompanyPick::of(RiskBook::companies($u), $args['company'] ?? '');
        if ($c->ask !== null) return $c->ask;
        $all = RiskBook::forReader($u, $c->id);
        $rows = array_map(fn (array $r) => ['risk' => $r['title'], 'score' => $r['score'], 'band' => $r['band'], 'likelihood' => $r['likelihood'], 'impact' => $r['severity'], 'exposure' => $r['amount'], 'currency' => $r['currency'], 'exposure_why' => $r['amount_why'],
            'controls' => $r['controls'], 'review_on' => $r['review_on'], 'needs' => $r['needs'] ?? $r['hidden_note']], array_slice($all, 0, AskPolicy::MAX_ROWS_PER_TOOL));
        $link = route('compliance.board', ['company' => $c->id, 'tab' => 'risks']);
        $t = RiskBook::totals($all);
        $today = today()->toDateString();
        $dark = RiskBook::totalsNote($all) !== null;
        $measured = [new MeasuredValue($dark ? 'المخاطرُ المسجَّلة (حالتُها محجوبةٌ عنك)' : 'المخاطرُ المفتوحة', (string) count($all), 'count', null, $link, $dark ? 'سجلّاتُ «خطر» لهذه الشركة، وقد يكون فيها ما أُغلق' : 'سجلّاتُ «خطر» غيرُ المغلقة لهذه الشركة', null, $today),
            new MeasuredValue('مخاطرُ لا يُعرف مبلغُها', (string) $t['unknown'], 'count', null, $link, 'بلا مبلغٍ أو بلا عملة، ولا تدخل في المجموع', null, $today)];
        foreach ($t['known'] as $cur => $sum) $measured[] = new MeasuredValue('التعرّضُ المعروف', $sum, 'currency', $cur, $link, $dark ? 'مجموعُ مبالغ المخاطر المكتوبة بهذه العملة وحدَها، وقد يكون فيها ما أُغلق' : 'مجموعُ مبالغ المخاطر المفتوحة المكتوبة بهذه العملة وحدَها', null, $today);
        $more = count($all) - count($rows);

        return AskToolResult::ok($rows, $measured, [], implode(' ', array_filter(['الشركة: ' . $c->name . '.', $all === [] ? 'لا خطرَ مفتوحاً مسجَّلاً لها يراه القارئ.' : null, $dark ? 'حالةُ المخاطر محجوبةٌ عن القارئ: لا تقل عن خطرٍ منها إنه مفتوحٌ أو مغلق.' : null, $more > 0 ? "وبقي {$more} غيرَ معروض: قل إن القائمةَ جزءٌ." : null, self::NOTE])), $more > 0, ['companies' => [$c->id]]);
    }

    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['companies'] ?? []));

        return $ids !== [] && array_diff($ids, RiskBook::companies($u)) === [];
    }
}
