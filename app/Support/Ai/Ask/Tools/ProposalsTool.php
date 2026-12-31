<?php

namespace App\Support\Ai\Ask\Tools;

use App\Models\AiProposal;
use App\Models\User;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Proposals\ProposalService;

/**
 * **«ما الاقتراحاتُ المعلّقة؟»** (C-042) — صندوقُ اقتراحات الذكاء نفسُه (`ProposalService::openFor`): ما يملك صاحبُ الجلسة قرارَه.
 *
 * يقرأ ولا يعتمد: القرارُ من بطاقته. والسببُ والدليلُ بعين القارئ كما في الشاشة.
 */
final class ProposalsTool implements AskTool
{
    /** ما يُسأل عنه، ووحداتُ سجلّاته */
    public const ABOUT = ['projects' => ['projects', 'tasks'], 'tasks' => ['tasks'], 'requests' => ['requests'], 'goals' => ['krs'], 'companies' => ['companies'], 'contracts' => ['contracts']];

    public function key(): string
    {
        return 'hub_proposals';
    }

    public function modules(): array
    {
        return [];
    }

    public function schema(User $u, array $catalog): ?array
    {
        if (! ProposalService::ready() || hub_is_client($u)) return null;

        return ['description' => 'اقتراحاتُ الذكاء المفتوحةُ التي تنتظر قرارَ **صاحبِ الجلسة**: ما الذي يُقترح، على أيِّ سجلّ، ولماذا. لا تعتمد ولا ترفض شيئاً.',
            'properties' => ['about' => ['type' => 'string', 'enum' => array_keys(self::ABOUT), 'description' => 'projects المشاريعُ ومهامُّها · tasks المهامُّ وحدَها · requests الطلبات · goals النتائجُ الرئيسية · companies متابعاتُ الشركات · contracts بنودُ العقود. وبلا وسيطٍ تعود كلُّها']]];
    }

    public function check(array $args): ?string
    {
        return null;
    }

    public function run(User $u, array $args): AskToolResult
    {
        $modules = self::ABOUT[$args['about'] ?? ''] ?? null;
        $all = ProposalService::openFor($u)->filter(fn (AiProposal $p) => ($modules === null || in_array($p->module, $modules, true)) && AskTools::sees($u, (string) $p->module, (string) $p->record_id))->values();
        $shown = $all->take(AskPolicy::MAX_ROWS_PER_TOOL);
        $titles = [];
        foreach ($shown->groupBy('module') as $m => $group) {
            $titles[$m] = AskTools::titles($u, (string) $m, array_values(array_map('strval', $group->pluck('record_id')->unique()->all())));
        }

        $rows = [];
        foreach ($shown as $p) {
            $act = ProposalService::action((string) $p->kind);
            $rows[] = array_filter(['what' => ProposalService::label((string) $p->kind), 'on' => $titles[$p->module][(string) $p->record_id] ?? null, 'module' => (string) $p->module, 'id' => (string) $p->record_id,
                'now' => $act === null && filled($p->current_value) ? (string) $p->current_value : null, 'proposed' => $act === null ? (string) $p->proposed_value : $act->summary($p),
                'why' => ProposalService::rationaleFor($u, $p), 'since' => $p->created_at?->toDateString(), 'expires' => $p->expires_at?->toDateString()], fn ($v) => $v !== null && $v !== '');
        }
        $more = $all->count() - count($rows);
        $measured = [new MeasuredValue('اقتراحاتٌ تنتظر قراري', (string) $all->count(), 'count', null, route('ai.proposals'), 'اقتراحاتُ الذكاء المفتوحةُ التي يملك صاحبُ الجلسة قرارَها' . ($modules === null ? '' : '، ممّا سُئل عنه'), null, null)];
        $note = implode(' ', array_filter([$rows === [] ? 'لا اقتراحَ مفتوحاً ينتظر قرارَه في هذا. وقد يكون لغيره ما لا يراه: لا تقل «لا اقتراحات في النظام».' : 'هذه اقتراحاتٌ لم تُعتمد: لا تقل إن القيمةَ المقترحة حاصلة.',
            $more > 0 ? "وبقي {$more} غيرَ معروض: قل إن القائمةَ جزءٌ." : null, 'والقرارُ من شاشة الاقتراحات لا من هنا.']));

        return AskToolResult::ok($rows, $measured, array_values(array_unique(array_map(fn (array $r) => $r['module'] . ':' . $r['id'], $rows))), $note, $more > 0,
            ['proposals' => $shown->pluck('id')->map(fn ($x) => (string) $x)->values()->all(), 'why' => $shown->filter(fn (AiProposal $p) => ! self::veiled($u, $p))->pluck('id')->map(fn ($x) => (string) $x)->values()->all()]);
    }

    /** يبقى لمن ما زال قرارُ كلٍّ منها له، ولو حُسم بعضُها منذ الجواب */
    public function stillVisible(User $u, array $seen): bool
    {
        $ids = array_map('strval', (array) ($seen['proposals'] ?? []));
        if (hub_is_client($u)) return false;
        if ($ids === []) return true;
        $rows = AiProposal::query()->whereKey($ids)->orderBy('id')->get();

        $why = array_map('strval', (array) ($seen['why'] ?? $ids));

        if ($rows->count() !== count($ids)) return false;
        foreach ($rows as $p) {
            if (! $p instanceof AiProposal || ! ProposalService::canAct($u, $p) || (in_array((string) $p->id, $why, true) && self::veiled($u, $p))) return false;
        }

        return true;
    }

    /** أحُجب عنه السببُ الآن؟ */
    private static function veiled(User $u, AiProposal $p): bool
    {
        return ProposalService::rationaleFor($u, $p) !== (string) $p->rationale;
    }
}
