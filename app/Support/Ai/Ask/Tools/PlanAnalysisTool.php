<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\User;
use App\Support\Insights\Decisions\Evidence;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\SectionAccess;

/** **«ما نقاطُ ضعفنا؟»** — بنودُ التحليل المكتوبة في الخطة، وكلُّ بندٍ بدليله أو يُقال إنه رأي. ولا بندَ من عند النموذج */
final class PlanAnalysisTool extends SectionTool
{
    protected const SECTION = SectionAccess::PLANS;

    protected const ABOUT = 'تحليلُ وضع الشركة كما كُتب في خطتها: القوةُ والضعفُ والفرصُ والتهديدات، والعواملُ من حولنا، وقوى السوق الخمس. وكلُّ بندٍ بدليله. **استعملها لكلِّ سؤالٍ عن نقاط القوة أو الضعف أو التهديدات.**';

    protected const NOTE = 'هذا ما كتبه الفريقُ لا ما قاسه Hub. وما `standing` فيه «رأي» أو «بلا دليل» لا يُقال حقيقة: قل إنه رأي. ولا تزد بنداً من عندك.';

    public function key(): string
    {
        return 'hub_plan_analysis';
    }

    protected function args(): array
    {
        return ['kind' => ['type' => 'string', 'enum' => array_keys(PlanDesk::PLACES), 'description' => implode('، ', array_map(fn (string $k, string $l) => "{$k}: {$l}", array_keys(PlanDesk::KINDS), PlanDesk::KINDS)) . '. وبلا نوعٍ تعود كلُّها']];
    }

    protected function read(User $u, CompanyPick $c, array $args): AskToolResult
    {
        $p = PlanPage::plans($u, $c->id)->firstWhere('state', '!=', 'ended');
        if ($p === null) return AskToolResult::unavailable('لا خطةَ استراتيجيةً مكتوبةٌ لهذه الشركة');
        $v = PlanDesk::inForce($p) ?? PlanDesk::latest($p);
        $all = PlanPage::analysis($u, $v);
        $rows = $refs = $also = [];
        $proven = 0;
        foreach ($all['groups'] as $kind => $places) {
            if (isset($args['kind']) && $args['kind'] !== $kind) continue;
            foreach ($places as $place => $points) foreach ($points as $x) {
                $from = [];
                foreach ($x['evidence']['rows'] as $e) {
                    $from[] = Evidence::ROLES[$e['role']] . ': ' . ($e['label'] ?? $e['statement'] ?? $e['url']) . ($e['seen_on'] ? ' (' . substr((string) $e['seen_on'], 0, 10) . ')' : '') . ($e['stale'] ? '، ' . $e['stale'] : '');
                    // ما سُمّي هنا يُعاد فحصُه بابه قبل عرض جوابٍ محفوظ
                    if ($e['link'] !== null && preg_match('~/m/([a-z0-9_]+)/([0-9a-f-]{36})~i', (string) $e['link'], $m) === 1) [$refs[], $also[]] = ["{$m[1]}:{$m[2]}", $m[1]];
                }
                $rows[] = ['analysis' => PlanDesk::KINDS[$kind], 'place' => PlanDesk::PLACES[$kind][$place], 'said' => $x['text'], 'standing' => $x['label'], 'because' => $x['because'], 'evidence' => implode('؛ ', $from) ?: null, 'hidden_evidence' => $x['evidence']['withheld'] ?: null];
                $proven += (int) $x['proven'];
            }
        }
        $link = route('strategy.show', $p->id);

        return self::told($u, $c, $rows, [self::count('بنودٌ بدليل', $proven, $link, 'لها دليلٌ يُفتح'), self::count('بنودٌ بلا دليلٍ كافٍ', count($rows) - $proven, $link, 'رأيٌ أو بلا دليل')], $refs, array_values(array_unique($also)),
            ["الخطة: {$p->name}، النسخة {$v->version}.", $v->state === 'in_force' ? null : 'هذه مسودةٌ لم تُعتمد: قل ذلك.', $rows === [] ? 'لم يُكتب في هذا التحليل شيء: قل ذلك، ولا تقترح بنوداً على أنها من الخطة.' : null]);
    }
}
