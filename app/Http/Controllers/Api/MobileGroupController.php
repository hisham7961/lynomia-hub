<?php

namespace App\Http\Controllers\Api;

use App\Models\Group\CompanyGroup;
use App\Models\Group\GroupRun;
use App\Models\User;
use App\Support\Group\Groups;
use App\Support\Group\Runs;
use App\Support\Group\Statement;
use App\Support\Group\StatementPage;
use App\Support\Platform\Api;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** قوائمُ مجموعات الشركات على الجوال: قراءةٌ وحدَها. والإرسالُ والاعتمادُ من الويب */
class MobileGroupController extends MobileWorkflowController
{
    /** `GET ops/groups` — ما أُرسل من القوائم واعتُمد، وما ينتظر هذا القارئ */
    public function groups(Request $r): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        /** @var User $u */
        $u = $r->user();
        if (! self::access($u)['groups']) return Api::error(Api::FORBIDDEN, 403, 'هذا القسم خارج صلاحيتك');
        $rows = [];
        $runs = Runs::of($u);
        $names = CompanyGroup::query()->whereIn('id', $runs->pluck('group_id')->all())->orderBy('id')->pluck('name', 'id');
        foreach ($runs as $run) $rows[] = self::row($u, $run, (string) $names[$run->group_id]);

        return $this->ok(['runs' => $rows, 'waiting' => count(array_filter($rows, fn (array $x) => $x['mine']))]);
    }

    /** `GET ops/groups/runs/{id}` — القوائمُ كما جُمِّدت */
    public function groupRun(Request $r, string $id): Response
    {
        $this->tagMobile($r);
        if ($deny = $this->denyClient()) return $deny;
        /** @var User $u */
        $u = $r->user();
        $p = StatementPage::run($u, $run = Runs::find($u, $id));
        ['c' => $c, 'names' => $names, 'sheet' => $sheet] = $p;
        $lines = fn (array $rows) => array_map(fn (array $x) => ['level' => $x['level'], 'label' => $x['label'], 'total' => $x['total'], 'cells' => array_map(fn ($k) => $x['cells'][$k] ?? null, $sheet['columns'])], $rows);

        return $this->ok(['run' => self::row($u, $run, $p['g']->name), 'currency' => $c['currency'], 'columns' => array_map(fn ($k) => $names[$k], $sheet['columns']), 'income' => $lines($sheet['income']), 'balance' => $lines($sheet['balance']),
            'between' => array_map(fn (array $m) => ['what' => $m['what'], 'a' => $names[$m['a']], 'b' => $names[$m['b']], 'removed' => $m['agreed'], 'unmatched' => ltrim($m['left'], '-')], $c['matches']),
            'notes' => array_map(fn (array $n) => ($n['company'] === null ? '' : $names[$n['company']] . ': ') . $n['text'], $c['notes']), 'changes' => $p['changes'], 'note' => $run->note, 'reason' => $run->decision_reason, 'prepared_by' => $p['by'], 'decided_by' => $p['decider'], 'why' => $p['why']]);
    }

    /** أيُعلَن القسمُ في `ops/overview`؟ @return array{groups: bool} */
    public static function access(?User $u): array
    {
        return ['groups' => $u !== null && Runs::areReady() && Statement::denied($u) === null && Groups::offers($u)];
    }

    /** @return array<string, mixed> */
    private static function row(User $u, GroupRun $r, string $group): array
    {
        return ['id' => (string) $r->id, 'group' => $group, 'from' => $r->from(), 'to' => $r->to(), 'state' => $r->state, 'label' => $r->label(), 'replaced' => $r->replaced_at !== null, 'prepared_at' => self::iso($r->prepared_at), 'decided_at' => self::iso($r->decided_at),
            'mine' => $r->state === 'waiting' && Runs::whyNotApprove($u, $r, Runs::companiesOf($r)) === null];
    }
}
