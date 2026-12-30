<?php

namespace App\Support\Insights\Commerce;

use App\Models\AiProposal;
use App\Models\Company;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Proposals\ActionProposal;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Insights\Sales\SalesFollowUp;
use App\Support\Ops\Remediation;
use App\Support\Sources\MirrorAudience;
use App\Support\Sources\RemovedSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * **مهمّةُ متابعةٍ واحدةٌ لحالات الشركة المفتوحة** — يقترحها الراصد ويعتمدها أو يرفضها إنسانٌ يقرأ الشاشةَ ويملك إنشاءَ
 * المهامّ، على مثال `SalesFollowUp` وبأدواته نفسِها (`ProposalService`، `Remediation`).
 *
 * والحالةُ التي حُسمت (اعتُمدت أو رُفضت أو سبقت آخرَ مهمّة) لا تُقترح ثانيةً في وقوعها نفسِه؛ والجديدةُ وحدَها تُقترح.
 * والمرفوضةُ لا تعود ولو أُطفئ الرصدُ وعاد فصار لها وقوعٌ جديد، حتى يراها الراصدُ تعافت (`recovered`).
 * ونصُّ المهمّة بلا مبالغ ولا أسماءِ عملاء: قد تُسند إلى من لا يراها. ولا أمرَ شراءٍ ولا كتابةَ في أودو.
 */
abstract class CaseFollowUp implements ActionProposal
{
    abstract public function watch(): CaseWatch;

    /** @param array<string, mixed> $cases حالاتُ التنبيه المفتوحة بمفاتيحها @return array{title: string, body: string}|null */
    abstract protected function words(string $companyId, array $cases): ?array;

    /** حالاتٌ تُتابَع من الشاشة بلا راصد، كما يراها هذا القارئ الآن @return list<string> */
    abstract protected function seen(User $u, string $companyId): array;

    abstract protected function screen(string $companyId, bool $absolute = true): string;

    /** صنفُ المعالجة في `Remediation::KINDS` */
    abstract protected function remedy(): string;

    /** الرصدُ الذي يقترحه */
    protected function source(): string
    {
        return 'commerce-watch';
    }

    public static function of(CaseWatch $w): self
    {
        return $w instanceof StockWatch ? new StockFollowUp() : new CustomerFollowUp();
    }

    public function propose(string $companyId): void
    {
        $kind = $this->watch()->kind();
        $new = $this->undecided($companyId);
        $t = $this->task($companyId);
        if ($new === [] || ($t !== null && ! hub_is_closed($t->status))) {
            ProposalService::withdrawAction($kind, $companyId);

            return;
        }
        $draft = $this->draft($companyId, $this->about($companyId, array_keys($new)));
        if ($draft === null) return;
        $state = array_column($new, 'episode');
        sort($state);
        ProposalService::proposeAction($kind, $companyId, implode(',', $state), $draft, $draft['title'], $this->source());
    }

    /** ما يُعدّ في نصّ المهمّة: الجديدُ من التنبيهات، ولمن يطوي ما زاد في سطرٍ كلُّ ما وراءه @param list<string> $new @return list<string> */
    protected function about(string $companyId, array $new): array
    {
        return $new;
    }

    /** المفتوحُ الذي لم يُحسم @return array<string, array{episode: string, since: string}> */
    private function undecided(string $companyId): array
    {
        $done = [];
        foreach ($this->decided($companyId, ['applied', 'rejected']) as $p) {
            $done += array_flip(explode(',', (string) $p->current_value));
            if ($p->status === 'rejected') $done += array_flip(self::standing($p));
        }
        $since = $this->task($companyId)?->created_at?->toDateTimeString();

        return array_filter($this->watch()->open($companyId), fn (array $c) => ! isset($done[$c['episode']]) && ! isset($done[strtok($c['episode'], ':')]) && ($since === null || $c['since'] > $since));
    }

    /** @param list<string> $status @return list<AiProposal> */
    private function decided(string $companyId, array $status): array
    {
        return array_values(AiProposal::query()->where('kind', $this->watch()->kind())->where('record_id', $companyId)->whereIn('status', $status)->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /** أرقامُ تنبيهات الحالات المرفوضة التي لم تتعافَ منذ رُفضت @return list<string> */
    private static function standing(AiProposal $p): array
    {
        return array_values(array_diff(array_map(fn (string $e) => (string) strtok($e, ':'), array_filter(explode(',', (string) $p->current_value))), array_map('strval', (array) ($p->evidence['recovered'] ?? []))));
    }

    /** بعد فحصٍ على أرقامٍ معلومة: ما رُفض ثم تعافى يصير خبراً جديداً إن عاد @param list<string> $still ما لم يتعافَ */
    public function recovered(string $companyId, array $still): void
    {
        foreach ($this->decided($companyId, ['rejected']) as $p) {
            if (($ids = self::standing($p)) === []) continue;
            $well = array_diff($ids, $this->watch()->idsOf($companyId, $still));
            if ($well !== []) $p->forceFill(['evidence' => ['recovered' => array_values(array_unique([...(array) ($p->evidence['recovered'] ?? []), ...$well]))]])->save();
        }
    }

    /** @param list<string> $cases @return array{title: string, due: string, body: string}|null */
    private function draft(string $companyId, array $cases): ?array
    {
        $w = $this->words($companyId, array_fill_keys($cases, true));

        return $w === null ? null : ['title' => mb_substr($w['title'], 0, 200), 'due' => now()->addDays(3)->toDateString(), 'body' => $w['body']];
    }

    public function task(string $companyId): ?Task
    {
        return Remediation::existing($this->key($companyId));
    }

    private function key(string $companyId): string
    {
        return $this->watch()->kind() . ':' . $companyId;
    }

    public function mayDecide(?User $u, string $companyId): bool
    {
        return $u !== null && hub_can($u, 'tasks', 'a') && ! hub_needs_approval($u, 'tasks', 'a') && $this->reads($u, $companyId);
    }

    /** أيقرأ أرقامَ هذه الحالات في هذه الشركة الآن؟ */
    protected function reads(User $u, string $companyId): bool
    {
        return MirrorAudience::companies($this->watch()->domain(), $u, [$companyId]) !== [];
    }

    /**
     * بشكل `SalesFollowUp::state` نفسِه، فتعرضه الشاشاتُ بقطعةٍ واحدة. ومن لا يقرأ أرقامَ الحالة لا يُقال له إن لها متابعة:
     * فالمتابعةُ لا تُفتح إلا بوقوع الحالة، ووجودُها خبرٌ عنها.
     *
     * @return array{task: ?array{id: string, title: string, status: string, open: bool}, taken: bool, proposal: ?AiProposal, can_decide: bool, draft: ?array<string, string>}
     */
    public function state(User $u, string $companyId): array
    {
        if (! $this->reads($u, $companyId)) return ['task' => null, 'taken' => false, 'proposal' => null, 'can_decide' => false, 'draft' => null];
        $t = $this->task($companyId);
        $seen = $t !== null && hub_scope(Task::query(), 'tasks', $u)->whereKey($t->id)->exists();
        $open = $t !== null && ! hub_is_closed($t->status);
        $can = $this->mayDecide($u, $companyId) && ! $open;
        $p = $can ? $this->proposal($u, $companyId) : null;

        return ['task' => $seen ? ['id' => (string) $t->id, 'title' => (string) $t->title, 'status' => (string) $t->status, 'open' => $open] : null,
            'taken' => $open && ! $seen, 'proposal' => $p, 'can_decide' => $can,
            'draft' => $p !== null ? self::stored($p) : ($can && ($cases = $this->seen($u, $companyId)) !== [] ? $this->draft($companyId, $cases) : null)];
    }

    /** @param array{title?: ?string, assignee_id?: ?string, due?: ?string} $input @return array{ok: bool, why?: string, task?: Task, created?: bool} */
    public function open(User $u, string $companyId, array $input): array
    {
        if (! $this->mayDecide($u, $companyId)) return ['ok' => false, 'why' => 'المهمّة تحتاج صلاحيةَ إنشاء المهامّ ورؤيةَ هذه الأرقام، بلا موافقةٍ مسبقة'];
        $had = $this->task($companyId);
        if ($had !== null && ! hub_is_closed($had->status)) return ['ok' => true, 'task' => $had, 'created' => false];
        $s = $this->state($u, $companyId);
        if ($s['proposal'] !== null) {
            $r = ProposalService::apply($u, $s['proposal'], null, $input);
            $t = $this->task($companyId);

            return $t !== null && ! hub_is_closed($t->status) ? ['ok' => true, 'task' => $t, 'created' => $r['ok']] : ['ok' => false, 'why' => (string) ($r['why'] ?? 'تعذّر فتحُ المهمّة')];
        }

        return $s['draft'] === null ? ['ok' => false, 'why' => 'لا حالةَ مفتوحةٌ تُتابَع'] : ['ok' => true] + $this->write($u, $companyId, $s['draft'], $input);
    }

    /** @return array{ok: bool, why?: string} */
    public function reject(User $u, string $companyId, string $reason): array
    {
        $p = $this->proposal($u, $companyId);

        return $p === null ? ['ok' => false, 'why' => 'لا اقتراحَ مفتوحاً'] : ProposalService::reject($u, $p, $reason);
    }

    private function proposal(User $u, string $companyId): ?AiProposal
    {
        return ProposalService::openFor($u, 'companies', $companyId)->first(fn (AiProposal $x) => $x->kind === $this->watch()->kind());
    }

    // ── عقدُ الاقتراح ──

    public function canAct(User $u, AiProposal $p): bool
    {
        return $this->mayDecide($u, (string) $p->record_id);
    }

    public function summary(AiProposal $p): string
    {
        return 'إنشاء مهمّة: ' . (self::stored($p)['title'] ?? '');
    }

    public function url(AiProposal $p): string
    {
        return $this->screen((string) $p->record_id);
    }

    public function stale(AiProposal $p): ?string
    {
        if (! $this->watch()->watched((string) $p->record_id)) return RemovedSource::note((string) $p->record_id) ?? 'أُوقف هذا الرصدُ للشركة';
        $open = array_column($this->watch()->open((string) $p->record_id), 'episode');

        return array_intersect(explode(',', (string) $p->current_value), $open) !== [] ? null : 'زالت الحالاتُ التي بُني عليها الاقتراح';
    }

    public function apply(User $u, AiProposal $p, array $input): array
    {
        return ['ok' => true, 'value' => (string) $this->write($u, (string) $p->record_id, self::stored($p), $input)['task']->id];
    }

    /** @return array<string, string> */
    private static function stored(AiProposal $p): array
    {
        return array_map('strval', (array) json_decode((string) $p->proposed_value, true));
    }

    /** @param array<string, string> $draft @return array{task: Task, created: bool} */
    private function write(User $u, string $companyId, array $draft, array $input): array
    {
        $to = trim((string) ($input['assignee_id'] ?? '')) ?: null;
        if ($to !== null && ! isset(SalesFollowUp::assignable($companyId)[$to])) {
            throw ValidationException::withMessages(['assignee_id' => 'هذا الشخص لا يرى مهامَّ هذه الشركة']);
        }
        $title = trim((string) ($input['title'] ?? '')) ?: $draft['title'];

        return DB::transaction(fn () => Remediation::open(['kind' => $this->remedy(), 'module' => $this->watch()->module(), 'record' => null, 'key' => $this->key($companyId),
            'title' => $title, 'name' => $title, 'body' => $draft['body'], 'company_id' => $companyId, 'project_id' => null, 'link' => $this->screen($companyId, false)],
            ['assignee_id' => $to, 'due' => trim((string) ($input['due'] ?? '')) ?: $draft['due']], $u));
    }

    protected static function company(string $companyId): string
    {
        return trim((string) Company::query()->whereKey($companyId)->value('name_ar'));
    }
}
