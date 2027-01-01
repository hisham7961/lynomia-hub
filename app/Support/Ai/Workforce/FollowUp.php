<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\AiRunStep;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ActionProposal;
use App\Support\Ai\Proposals\JudgedTogether;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Ops\Remediation;
use App\Support\Platform\BusinessDate;
use Illuminate\Support\Collection;

/**
 * **ما يريد الموظفُ الرقميُّ فعلَه في Hub:** مهمّةُ متابعةٍ يفتحها من يعتمدها، بحقِّه هو. والمحجوبُ عنه مصدرُها لا يراها.
 * بصمتُها الموظفُ مع الحال (`Readings::state`): حالٌ واحدةٌ لا يُقترح لها مرّتين ولو تعدّدت الجولات.
 */
final class FollowUp implements ActionProposal, JudgedTogether
{
    public const KIND = 'workforce_followup';

    private const STATES = ['open' => 'تنتظر اعتماداً', 'applied' => 'فُتحت', 'rejected' => 'رُفضت', 'superseded' => 'طُويت', 'expired' => 'انتهت مدّتها'];

    /** @return array{title:string, why:string, run:string} */
    private static function draft(AiProposal $p): array
    {
        $d = (array) json_decode((string) $p->proposed_value, true);

        return ['title' => (string) ($d['title'] ?? ''), 'why' => (string) ($d['why'] ?? ''), 'run' => (string) ($d['run'] ?? $p->current_value)];
    }

    private static function run(AiProposal $p): ?AiRun
    {
        return AiRun::query()->with('deployment')->find(self::draft($p)['run']);
    }

    /** @return array{ok:bool, why?:string} */
    public static function propose(AiRun $run, string $title, string $why, string $by): array
    {
        /** @var Collection<int, AiRunStep> $steps */
        $steps = $run->steps()->get();
        $state = Readings::state($run->deployment_id, $steps);
        $before = AiProposal::query()->where('kind', self::KIND)->where('current_value', $state)->latest('created_at')->latest('id')->get();
        $no = match (true) {
            $before->contains(fn (AiProposal $p) => $p->status === 'open' && $p->record_id !== $run->task_id && ($p->expires_at === null || $p->expires_at->isFuture())) => 'لهذه الحال اقتراح سابق ينتظر الاعتماد',
            $before->first()?->status === 'rejected' => 'رُفض اقتراح سابق لهذه الحال نفسها',
            ($t = Remediation::existing('digital:' . $state)) !== null && ! hub_is_closed($t->status) => 'مهمة المتابعة لهذه الحال مفتوحة',
            default => null,
        };
        if ($no !== null) return ['ok' => false, 'why' => $no];

        $r = ProposalService::proposeAction(self::KIND, $run->task_id, $state, ['title' => $title, 'why' => $why, 'run' => $run->id], 'اقترحها «' . $by . '» (موظف رقمي) مع مسودته على المهمة.', 'workforce');
        if ($r['ok'] && $run->came_from === 'self') {
            // دورتُه الأحدثُ أصدقُ من الأقدم: اقتراحٌ واحدٌ ينتظر من دوراته لا واحدٌ لكلِّ يوم
            $own = AiRun::query()->where('deployment_id', $run->deployment_id)->where('came_from', 'self')->where('task_id', '!=', $run->task_id)->select('task_id');
            foreach (AiProposal::query()->where('kind', self::KIND)->where('status', 'open')->tap(fn ($q) => $q->whereIn('record_id', $own))->pluck('record_id')->unique() as $id) ProposalService::withdrawAction(self::KIND, (string) $id);
        }

        return $r['ok'] ? ['ok' => true] : ['ok' => false, 'why' => (string) ($r['why'] ?? '')];
    }

    public function canAct(User $u, AiProposal $p): bool
    {
        return self::may($u) && ($r = self::run($p)) !== null && Drafts::readable($u, $r) && Reviews::unchecked([$r]) === [];
    }

    /** اعتمادُها إنشاءُ مهمّة: من يمرّ إنشاؤه بالموافقات لا يلتفّ عليها من هنا */
    public static function may(User $u): bool
    {
        return hub_can($u, 'tasks', 'a') && ! hub_needs_approval($u, 'tasks', 'a');
    }

    /** ينتظر حكماً: مفتوحٌ لم تنتهِ مدّتُه ولم يزل ما بُني عليه */
    private static function live(AiProposal $p): bool
    {
        return $p->status === 'open' && ($p->expires_at === null || ! $p->expires_at->isPast()) && self::gone(self::run($p)) === null;
    }

    /** ما ينتظر حكماً من اقتراح هذه الجولة. وما انتقل إلى جولةٍ بعدها ليس لها: يُحكم على ما قُرئ */
    public static function openOf(AiRun $r): ?AiProposal
    {
        return ! ProposalService::ready() ? null : AiProposal::query()->where('kind', self::KIND)->where('record_id', $r->task_id)->where('status', 'open')->latest('created_at')->latest('id')->get()
            ->first(fn (AiProposal $p) => self::draft($p)['run'] === $r->id && self::live($p));
    }

    public function openAmong(User $u, Collection $ps): array
    {
        if (! self::may($u)) return [];
        $of = $ps->mapWithKeys(fn (AiProposal $p) => [(string) $p->id => self::draft($p)['run']]);
        $runs = AiRun::query()->tap(fn ($q) => $q->whereIn('id', $of->unique()->values()))->get()->filter(fn (AiRun $r) => self::gone($r) === null);
        $ok = array_diff_key(Drafts::readableAmong($u, $runs), Reviews::unchecked($runs));

        return array_values($of->filter(fn (string $run) => isset($ok[$run]))->keys()->map(fn ($id) => (string) $id)->all());
    }

    public function summary(AiProposal $p): string
    {
        $d = self::draft($p);

        return 'تُفتح مهمة متابعة. ما يقترحه: ' . $d['title'] . ($d['why'] === '' ? '' : ' — ' . $d['why']);
    }

    /** لا صفحةَ تُعدَّل فيها قبل الاعتماد: تُعتمد أو تُرفض، والمسودةُ فوقها في صفحة المهمّة نفسِها */
    public function url(AiProposal $p): ?string
    {
        return null;
    }

    public function stale(AiProposal $p): ?string
    {
        return self::gone(self::run($p));
    }

    private static function gone(?AiRun $r): ?string
    {
        return match (true) {
            $r === null => 'لم تعد جولة العمل موجودة',
            in_array($r->state, ['returned', 'stopped'], true) => 'أُعيدت المسودة التي بُني عليها أو أُنهيت',
            in_array($r->state, ['review', 'accepted'], true) => null,
            default => 'المسودة لم تكتمل بعد',
        };
    }

    /**
     * ما كتبه يبقى في صفحة المهمّة الأصل خلف مصادره. والمهمّةُ الجديدةُ يراها كلُّ من يرى المهام، فلا رقمَ فيها ولا اسمَ صنفٍ أو عميل.
     */
    public function apply(User $u, AiProposal $p, array $input): array
    {
        $r = self::run($p);
        if ($r === null || self::draft($p)['title'] === '') return ['ok' => false, 'why' => 'الاقتراح ناقص'];
        $by = '«' . $r->deployment?->name . '» (موظف رقمي)';
        $about = Roles::get((string) $r->deployment?->role_key)['round'] ?? 'متابعة';
        $res = Remediation::open(['kind' => 'digital', 'module' => 'tasks', 'record' => (string) $p->record_id, 'key' => 'digital:' . $p->current_value, 'title' => $about . ' — ' . BusinessDate::today(),
            'body' => 'متابعة اقترحها ' . $by . ' مع مسودته، واعتمدها إنسان. ما المطلوب وأرقامه في المهمة التي فُتحت منها، لمن يرى مصادرها.',
            'company_id' => $r->company_id, 'project_id' => $r->task?->project_id, 'name' => $about, 'link' => route('m.show', ['tasks', $p->record_id], false) . '#run-' . $r->id], $input, $u);

        return ['ok' => true, 'value' => (string) $res['task']->id];
    }

    /**
     * ما اقترحه في جولات مهمّةٍ وما صار إليه — يُعرض مع المسودة لمن يقرؤها وحدَه.
     *
     * @return array<string, array{title:string, why:string, state:string, state_label:string, task_id:?string, can_decide:bool}> بمعرّف الجولة
     */
    public static function ofTask(User $u, string $taskId): array
    {
        return self::ofTasks($u, [$taskId]);
    }

    /** @param list<string> $taskIds @return array<string, array{title:string, why:string, state:string, state_label:string, task_id:?string, can_decide:bool}> بمعرّف الجولة */
    public static function ofTasks(User $u, array $taskIds): array
    {
        $all = $taskIds === [] || ! ProposalService::ready() ? collect() : AiProposal::query()->where('kind', self::KIND)->tap(fn ($q) => $q->whereIn('record_id', $taskIds))->oldest('created_at')->oldest('id')->get();
        $to = Drafts::tasks($u, $all->where('status', 'applied')->pluck('applied_value')->map(strval(...)));
        $out = [];
        foreach ($all as $p) {
            $d = self::draft($p);
            $t = $p->status === 'applied' ? $to[(string) $p->applied_value] ?? null : null;
            $out[$d['run']] = ['title' => $d['title'], 'why' => $d['why'], 'state' => (string) $p->status, 'state_label' => self::STATES[$p->status] ?? (string) $p->status, 'task_id' => $t === null ? null : (string) $t->id,
                'can_decide' => self::live($p) && ProposalService::canAct($u, $p)];
        }

        return $out;
    }
}
