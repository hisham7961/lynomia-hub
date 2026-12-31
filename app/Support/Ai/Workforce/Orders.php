<?php

namespace App\Support\Ai\Workforce;

use App\Http\Controllers\Web\ModuleController;
use App\Models\AiBudget;
use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\AiRunStep;
use App\Models\AiUsageEvent;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiCost;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Platform\Redactor;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** **العملُ مهمّةٌ على اللوحة نفسها:** تُسند إلى موظفٍ رقميّ، ويكتب مسودة، ويقبلها إنسانٌ أو يعيدها بسبب */
final class Orders
{
    public const AUDIT_GIVE = 'إسناد مهمة إلى موظف رقمي';

    public const AUDIT_TAKE = 'سحب مهمة من موظف رقمي';

    public const AUDIT_ACCEPT = 'قبول ناتج موظف رقمي';

    public const AUDIT_RETURN = 'إعادة ناتج موظف رقمي';

    public const AUDIT_AGAIN = 'إعادة تشغيل عمل موظف رقمي';

    public const WHY_CLOSED = 'أُغلقت المهمة قبل أن تُحسم المسودة';

    public const WHY_DELETED = 'حُذفت المهمة';

    private const NOT_YOURS = 'مسؤول المهمة ليس لك أن تغيّره';

    /** بعدها يُنجزها إنسان: إعادةٌ سادسةٌ كلفةٌ بلا فائدة */
    public const MAX_ROUNDS = 5;

    /** ما يُكتب في الإسناد بأسمائه، وما يُقال حين لا يصحّ — للويب والجوال */
    public const NAMES = ['title' => 'المطلوب', 'what' => 'التفصيل', 'due' => 'الموعد', 'task' => 'المهمة', 'project' => 'المشروع', 'cap' => 'سقف الكلفة'];

    public const SAYS = ['project.required' => 'اختر المشروع', 'project.in' => 'المشروع خارج ما تراه في هذه الشركة', 'due.date_format' => 'اكتب الموعد تاريخاً مثل 2026-12-31', 'task.uuid' => 'اختر المهمة من القائمة'];

    /** @param bool $new مهمّةٌ جديدة، لا قائمةٌ تُسلَّم إليه @return array<string, list<mixed>> */
    public static function rules(User $u, AiDeployment $d, bool $new): array
    {
        return ['title' => ['nullable', 'string', 'max:300'], 'what' => ['nullable', 'string', 'max:4000'], 'due' => ['nullable', 'date_format:Y-m-d'], 'task' => ['nullable', 'uuid'],
            'cap' => ['nullable', 'string', 'max:20', fn (string $a, mixed $v, \Closure $no) => is_string($v) && Money::micro($v) === null ? $no('اكتب سقف الكلفة مبلغاً موجباً بالدولار') : null],
            'project' => [Rule::requiredIf($new && self::needsProject()), 'nullable', Rule::in(array_keys(self::projects($u, $d)))]];
    }

    /** أتطلب المهمّةُ مشروعاً؟ من سجلّ الوحدة لا من هنا */
    public static function needsProject(): bool
    {
        return (bool) (collect((array) (hub_mod('tasks')['fields'] ?? []))->firstWhere('key', 'projectId')['required'] ?? false);
    }

    /** مشاريعُ شركته ممّا يعرضه نموذجُ المهمّة لهذا القارئ @return array<string, string> */
    public static function projects(User $u, AiDeployment $d): array
    {
        $mine = Project::query()->where('company_id', $d->company_id)->pluck('id')->flip();

        return array_filter(hub_ref_options_scoped('projects', null, $u), fn ($id) => isset($mine[$id]), ARRAY_FILTER_USE_KEY);
    }

    /** ما أُرسل بعد `rules`: مهمّةٌ قائمةٌ تُسلَّم إليه، أو جديدةٌ تُكتب له @param array<string, mixed> $in @return array{ok:bool, why?:string, task?:Task} */
    public static function place(User $u, AiDeployment $d, array $in): array
    {
        $cap = filled($in['cap'] ?? null) ? Money::micro((string) $in['cap']) : null;
        if (filled($in['task'] ?? null)) return self::hand($u, $d, (string) $in['task'], $cap);

        return self::give($u, $d, (string) ($in['title'] ?? ''), (string) ($in['what'] ?? ''), $in['due'] ?? null, $in['project'] ?? null, $cap);
    }

    /** أله أن يُسند إليه عملاً؟ null = نعم، ويبقى أن يصحّ الآن */
    public static function mayNotGive(User $u, AiDeployment $d, bool $new = true): ?string
    {
        if (! TwoPeople::isPerson($u) || ! Door::runs($u, $d)) return 'يُسند إليه الشخص المسؤول عنه أو من يدير مركز الذكاء';
        if (! hub_can($u, 'tasks', $new ? 'a' : 'e') || hub_needs_approval($u, 'tasks', $new ? 'a' : 'e')) return 'لا تملك ' . ($new ? 'إنشاء' : 'تعديل') . ' المهام مباشرة';

        return self::mayNotAssign($u);
    }

    /**
     * الإسنادُ كتابةٌ لحقل «المسؤول» في المهمّة: من حُجب عنه أو له قراءتُه فقط لا يُسند. ويُقال له الشيءُ نفسُه أيّاً كانت
     * المهمّةُ وقبل أن تُقرأ، فلا يعرف من الردّ بيد من هي. null = له ذلك. والسحبُ إيقافٌ لا إسناد (`mayNotTake`)
     */
    public static function mayNotAssign(User $u): ?string
    {
        return hub_field_mode($u, 'tasks', 'assigneeId') === '' ? null : self::NOT_YOURS;
    }

    /** لماذا لا يُسند إليه هذا الشخصُ عملاً الآن؟ null = يُسند */
    public static function cannotGive(User $u, AiDeployment $d, bool $new = true): ?string
    {
        if (($no = self::mayNotGive($u, $d, $new)) !== null) return $no;
        $j = Judge::of($d->id, Acts::DRAFT);

        return $j->ok() ? null : $j->why;
    }

    /** @return array{ok:bool, why?:string, task?:Task} */
    public static function give(User $u, AiDeployment $d, string $title, string $what = '', ?string $due = null, ?string $project = null, ?int $cap = null): array
    {
        if (($no = self::cannotGive($u, $d)) !== null) return ['ok' => false, 'why' => $no];
        $title = mb_substr(trim(Redactor::text($title)), 0, 300);
        if ($title === '') return ['ok' => false, 'why' => 'اكتب المطلوب'];

        return DB::transaction(function () use ($u, $d, $title, $what, $due, $project, $cap) {
            $t = new Task(['title' => $title, 'description' => mb_substr(trim(Redactor::text($what)), 0, 4000) ?: null, 'status' => 'جديدة', 'priority' => 'متوسطة', 'due' => $due,
                'company_id' => $d->company_id, 'project_id' => $project]);
            $t->forceFill(['created_by' => $u->id, 'assignee_deployment_id' => $d->id])->save();
            self::cap($t, $cap);
            self::queue($t, $d, $u);
            hub_audit(self::AUDIT_GIVE, 'tasks', (string) $t->id, $title, ['after' => ['assignee_deployment_id' => $d->id, 'name' => $d->name]]);

            return ['ok' => true, 'task' => $t];
        });
    }

    /**
     * (C-063) سقفٌ لهذه المهمّة وحدَها عبر جولاتها كلِّها: ميزانيّةٌ بنطاق `order` في `AiBudgets`. لا يفتح شيئاً: سقوفُ الشروط والميزانيّات فوقه باقية.
     * وسقفٌ وُضع لها من قبل لا يُرفع من هنا، يُخفَض وحدَه. ولا عنوانَ للمهمّة فيه: من يقرأ الميزانيّاتِ قد لا يراها.
     */
    private static function cap(Task $t, ?int $micro): void
    {
        if ($micro === null) return;
        $b = AiBudget::query()->where('scope_type', 'order')->where('scope_id', $t->id)->oldest('id')->tap(fn ($q) => $q->lockForUpdate())->first();
        if ($b === null) AiBudget::create(['key' => 'order-' . substr(hash_hmac('sha256', (string) $t->id, (string) config('app.key')), 0, 32), 'label' => 'سقف مهمة', 'scope_type' => 'order', 'scope_id' => (string) $t->id, 'period' => 'total', 'limit_micro' => $micro, 'currency' => AiCost::CURRENCY, 'enforce' => true, 'enabled' => true]);
        elseif (! $b->enabled || ! $b->enforce || $b->limit_micro === null || (int) $b->limit_micro > $micro) $b->update(['limit_micro' => $micro, 'enabled' => true, 'enforce' => true]);
        // ما أُنفق عليها قبل السقف منه
        $row = AiBudgets::periodRow($b ?? AiBudget::query()->where('scope_type', 'order')->where('scope_id', $t->id)->oldest('id')->firstOrFail());
        $spent = Money::counted(AiUsageEvent::query()->where('order_id', $t->id));
        if ((int) $row->spent_micro < $spent) $row->forceFill(['spent_micro' => $spent])->save();
    }

    /** سقفٌ وُضع للمهمّة من قبل لا يُرفع من هنا، فلا يُقال «تمّ» لما لم يقع */
    private static function capAbove(string $taskId, ?int $micro): bool
    {
        return $micro !== null && AiBudget::query()->where('scope_type', 'order')->where('scope_id', $taskId)->where('enabled', true)->where('enforce', true)->whereNotNull('limit_micro')->where('limit_micro', '<', $micro)->exists();
    }

    /** من يأخذ هذه المهمّةَ الآن بيد هذا القارئ @return array<string, string> */
    public static function whoCanTake(User $u, Task $t): array
    {
        if (self::mayNotAssign($u) !== null || filled($t->assignee_id) || filled($t->assignee_deployment_id) || $t->private || blank($t->company_id) || hub_is_closed($t->status)) return [];

        $mine = AiDeployment::query()->where('company_id', $t->company_id)->where('state', 'active')->oldest('created_at')->oldest('id')->get()
            ->filter(fn (AiDeployment $d) => self::mayNotGive($u, $d, false) === null);
        $now = Judge::many($mine->pluck('id')->all(), Acts::DRAFT);

        return $mine->filter(fn (AiDeployment $d) => $now[$d->id]->ok())->mapWithKeys(fn (AiDeployment $d) => [$d->id => $d->name . '، ' . Roles::title($d->role_key)])->all();
    }

    /** مهمّةٌ قائمةٌ على اللوحة بلا مسؤول @return array{ok:bool, why?:string} */
    public static function hand(User $u, AiDeployment $d, string $taskId, ?int $cap = null): array
    {
        if (($no = self::cannotGive($u, $d, false)) !== null) return ['ok' => false, 'why' => $no];

        return DB::transaction(function () use ($u, $d, $taskId, $cap) {
            $t = Drafts::task($u, $taskId) === null ? null : Task::query()->whereKey($taskId)->tap(fn ($q) => $q->lockForUpdate())->first();
            $no = match (true) {
                $t === null => 'هذه المهمة خارج ما تراه',
                (string) $t->company_id !== $d->company_id => 'المهمة ليست لشركة هذا الموظف الرقمي',
                (bool) $t->private => 'المهمة خاصة، فلا تُسند إلى موظف رقمي',
                hub_is_closed($t->status) => 'المهمة مغلقة',
                filled($t->assignee_id) => 'للمهمة مسؤول. أزله أولاً إن أردت إسنادها إلى موظف رقمي',
                filled($t->assignee_deployment_id) => 'المهمة مسندة إلى موظف رقمي',
                AiRun::query()->where('task_id', $t->id)->count() >= self::MAX_ROUNDS => 'بلغت هذه المهمة حدّ جولاتها. أنجزها بنفسك',
                self::capAbove((string) $t->id, $cap) => 'للمهمة سقف أقل وُضع من قبل. يرفعه من يدير الميزانيات',
                default => null,
            };
            if ($no !== null || $t === null) return ['ok' => false, 'why' => $no];
            $t->forceFill(['assignee_deployment_id' => $d->id])->save();
            self::cap($t, $cap);
            self::queue($t, $d, $u);
            hub_audit(self::AUDIT_GIVE, 'tasks', $taskId, $t->title, ['after' => ['assignee_deployment_id' => $d->id, 'name' => $d->name]]);

            return ['ok' => true];
        });
    }

    private static function queue(Task $t, AiDeployment $d, User $by, ?string $note = null): AiRun
    {
        return AiRun::create(['task_id' => $t->id, 'deployment_id' => $d->id, 'version_id' => $d->version_id, 'company_id' => $d->company_id, 'number' => 1 + (int) AiRun::query()->where('task_id', $t->id)->max('number'),
            'came_from' => 'person', 'asked_by' => $by->id, 'state' => 'queued', 'note' => $note]);
    }

    /**
     * أله أن يسحب هذه المهمّة؟ null = نعم. والمسؤولُ حقلٌ فيها: من ليس له أن يغيّره لا يغيّره من هنا، ويُقال له الشيءُ نفسُه
     * بيد من كانت، فلا يعرف من الردّ ما حُجب عنه. ومن يُسأل عن هذا الموظف يعرف عملَه.
     */
    public static function mayNotTake(User $u, Task $t): ?string
    {
        if (! TwoPeople::isPerson($u) || ! hub_can($u, 'tasks', 'e') || hub_needs_approval($u, 'tasks', 'e')) return 'لا تملك تعديل المهام مباشرة';
        $d = self::holder($t);

        return $d !== null && Door::runs($u, $d) ? null : self::mayNotAssign($u);
    }

    /** الموظفُ الرقميُّ الذي بيده المهمّةُ الآن */
    private static function holder(Task $t): ?AiDeployment
    {
        $id = $t->getAttribute('assignee_deployment_id');

        return blank($id) ? null : AiDeployment::query()->find($id);
    }

    /** لماذا لا يسحبها الآن؟ null = يسحبها */
    public static function cannotTake(User $u, Task $t): ?string
    {
        return self::mayNotTake($u, $t) ?? match (true) {
            self::holder($t) === null => 'المهمة ليست بيد موظف رقمي',
            hub_is_closed($t->status) => 'المهمة مغلقة',
            default => null,
        };
    }

    /** تعود المهمّةُ إلى البشر، وينتهي ما بدأه فيها قبل خطوته التالية @return array{ok:bool, why?:string} */
    public static function take(User $u, string $taskId): array
    {
        return DB::transaction(function () use ($u, $taskId) {
            $t = Drafts::task($u, $taskId) === null ? null : Task::query()->whereKey($taskId)->tap(fn ($q) => $q->lockForUpdate())->first();
            $no = $t === null ? 'المهمة ليست بيد موظف رقمي' : self::cannotTake($u, $t);
            $d = $t === null ? null : self::holder($t);
            if ($no !== null || $t === null || $d === null) return ['ok' => false, 'why' => $no];
            $t->forceFill(['assignee_deployment_id' => null])->save();
            foreach (AiRun::query()->where('task_id', $t->id)->tap(fn ($q) => $q->whereIn('state', AiRun::OPEN))->oldest('id')->tap(fn ($q) => $q->lockForUpdate())->get() as $r) self::close($r, 'سُحبت المهمة منه');
            hub_audit(self::AUDIT_TAKE, 'tasks', $taskId, $t->title, ['before' => ['assignee_deployment_id' => $d->id, 'name' => $d->name]]);

            return ['ok' => true];
        });
    }

    public static function close(AiRun $r, string $why): void
    {
        $r->forceFill(['state' => 'stopped', 'why' => $why, 'lease' => null, 'lease_until' => null, 'finished_at' => $r->finished_at ?? now()])->save();
        AiRunStep::query()->where('run_id', $r->id)->update(['result' => null]);
        ProposalService::withdrawAction(FollowUp::KIND, $r->task_id);
    }

    /** انتهت المهمّةُ من أيِّ باب: لا جولةَ مفتوحةً عليها ولا مسودةَ تنتظر. وما حُسم لا يُمسّ */
    public static function taskEnded(string $taskId, string $why): void
    {
        DB::transaction(function () use ($taskId, $why) {
            foreach (AiRun::query()->where('task_id', $taskId)->tap(fn ($q) => $q->whereIn('state', AiRun::OPEN))->oldest('id')->tap(fn ($q) => $q->lockForUpdate())->get() as $r) self::close($r, $why);
        });
    }

    /** استُعيدت مهمّةٌ محذوفة: المسودةُ التي أنهاها الحذفُ وحدَه تعود تنتظر */
    public static function taskBack(Task $t): void
    {
        if (hub_is_closed($t->status)) return;
        $r = AiRun::query()->where('task_id', $t->id)->latest('number')->first();
        if ($r !== null && $r->state === 'stopped' && $r->why === self::WHY_DELETED && $r->result !== null) $r->forceFill(['state' => 'review', 'why' => null])->save();
    }

    /** ما كُتب إغلاقُ مهمّته خارج النموذج (استعلامٌ مباشر) يلحقه العاملُ في دورته */
    public static function sweep(): int
    {
        $gone = AiRun::query()->tap(fn ($q) => $q->whereIn('state', AiRun::OPEN)->whereNotExists(fn ($t) => hub_open_scope($t->select(DB::raw('1'))->from('tasks')->whereColumn('tasks.id', 'ai_runs.task_id')->whereNull('tasks.deleted_at'), 'tasks.status'))->limit(200))
            ->oldest('id')->get(['id', 'task_id']);
        foreach ($gone->pluck('task_id')->unique() as $id) self::taskEnded((string) $id, Task::query()->whereKey($id)->exists() ? self::WHY_CLOSED : self::WHY_DELETED);

        return $gone->count();
    }

    /** أله أن يعيد تشغيل ما توقّف؟ null = نعم */
    public static function mayNotRestart(User $u, AiRun $r): ?string
    {
        return $r->deployment !== null && TwoPeople::isPerson($u) && Door::runs($u, $r->deployment) ? null : 'يعيد تشغيله الشخص المسؤول عنه أو من يدير مركز الذكاء';
    }

    /** ينتظر موعداً (سقفٌ يُفتح غداً، أو مزوّدٌ لم يردّ): لمن رفع السقفَ ألّا ينتظره */
    public static function waitsForItsTime(AiRun $r): bool
    {
        return $r->state === 'queued' && $r->not_before !== null && $r->not_before->isFuture();
    }

    /** ما تعذّر يُعاد إلى الصفّ بقرار إنسان: يُكمل من حيث وقف، والنداءُ الذي لم يُعرف ردُّه يُنادى من جديد بكلفةٍ جديدة @return array{ok:bool, why?:string} */
    public static function again(User $u, AiRun $r): array
    {
        $d = $r->deployment;
        if ($d === null || ($no = self::mayNotRestart($u, $r)) !== null) return ['ok' => false, 'why' => $no ?? 'لم يعد هذا الموظف الرقمي موجوداً'];
        $j = Judge::of($d->id, Acts::DRAFT, null, $r);
        if (! $j->ok() && ! $j->pauses()) return ['ok' => false, 'why' => $j->why];
        if (self::waitsForItsTime($r)) {
            if (AiRun::query()->whereKey($r->id)->where('state', 'queued')->update(['why' => null, 'rests' => 0, 'not_before' => null, 'updated_at' => now()]) !== 1) return ['ok' => false, 'why' => 'بدأ العمل قبل لحظة'];
            hub_audit(self::AUDIT_AGAIN, 'tasks', $r->task_id, Task::withTrashed()->whereKey($r->task_id)->value('title'), ['after' => ['run' => $r->id, 'name' => $d->name]]);

            return ['ok' => true];
        }
        // قراءةٌ لم تجد رقماً تُعاد من أوّلها، وما قُرئ أمسِ لا يُكتب منه اليوم
        $won = DB::transaction(function () use ($r) {
            if (AiRun::query()->whereKey($r->id)->where('state', 'blocked')->update(['state' => 'queued', 'why' => null, 'rests' => 0, 'not_before' => null, 'updated_at' => now()]) !== 1) return false;
            AiRunStep::query()->where('run_id', $r->id)->whereNotIn('state', ['unclear', 'failed'])->update(['state' => 'failed', 'result' => null, 'why' => 'أُعيد التشغيل من البداية', 'updated_at' => now()]);

            return true;
        });
        if (! $won) return ['ok' => false, 'why' => 'هذا العمل ليس متوقفاً'];
        hub_audit(self::AUDIT_AGAIN, 'tasks', $r->task_id, Task::withTrashed()->whereKey($r->task_id)->value('title'), ['after' => ['run' => $r->id, 'name' => $d->name]]);

        return ['ok' => true];
    }

    /** @return array{ok:bool, why?:string} */
    public static function accept(User $u, AiRun $r): array
    {
        if (($no = Drafts::cannotFinish($u)) !== null) return ['ok' => false, 'why' => $no];
        try {
            return self::decide($u, $r, function (AiRun $r, Task $t) use ($u): void {
                if (($no = Reviews::waits($u, $r)) !== null) throw new \DomainException($no);
                $r->forceFill(['state' => 'accepted', 'decided_by' => $u->id, 'decided_at' => now()])->save();
                if (hub_field_mode($u, 'tasks', 'progress') === '') $t->setAttribute('progress', 100);
                // بابُ الحالة نفسُه الذي يمرّ به السحبُ والجوال: قيودُه وختمُه وما يُطلقه
                app(ModuleController::class)->applyStatusTransition((array) hub_mod('tasks'), 'tasks', $t, 'مكتملة');
                hub_audit(self::AUDIT_ACCEPT, 'tasks', (string) $t->id, $t->title, ['after' => ['run' => $r->id, 'round' => $r->number]]);
            });
        } catch (\DomainException $e) {
            return ['ok' => false, 'why' => $e->getMessage()];
        } catch (HttpExceptionInterface $e) {
            return ['ok' => false, 'why' => $e->getMessage() !== '' ? $e->getMessage() : 'لا تُكمل هذه المهمة الآن'];
        }
    }

    /** @return array{ok:bool, why?:string} */
    public static function giveBack(User $u, AiRun $r, string $why, ?string $fault = null): array
    {
        $why = mb_substr(trim(Redactor::text($why)), 0, 1000);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب ما ينقصها ليُصلحه'];
        if (($no = self::cannotReturn($r)) !== null) return ['ok' => false, 'why' => $no];

        $fault = isset(Reviews::FAULTS[(string) $fault]) && Reviews::ready() ? ['fault' => $fault] : [];

        return self::decide($u, $r, function (AiRun $r, Task $t) use ($u, $why, $fault): void {
            $r->forceFill(['state' => 'returned', 'decided_by' => $u->id, 'decided_at' => now(), 'decision_note' => $why] + $fault)->save();
            ProposalService::withdrawAction(FollowUp::KIND, $r->task_id);
            if ($r->deployment !== null) self::queue($t, $r->deployment, $u, $why);
            hub_audit(self::AUDIT_RETURN, 'tasks', (string) $t->id, $t->title, ['after' => ['run' => $r->id, 'round' => $r->number]]);
        });
    }

    /** لماذا لا تُعاد إلى كاتبها، أياً كان من يسأل؟ null = تُعاد */
    public static function cannotReturn(AiRun $r): ?string
    {
        if ($r->deployment === null || $r->deployment->state !== 'active') return 'انتهى عمل هذا الموظف الرقمي. اقبل المسودة، أو اسحب المهمة وأنجزها بنفسك';
        // جولةُ الإصلاح جولةٌ جديدةٌ من تفويضه
        if (($no = Mandates::whyNot($r->deployment)) !== null) return $no . '. اقبل المسودة، أو اسحب المهمة، أو يفوّضه المالك من جديد';

        return $r->number >= self::MAX_ROUNDS ? 'بلغت هذه المهمة حدّ جولاتها. اسحبها وأنجزها بنفسك' : null;
    }

    /** @param \Closure(AiRun, Task): void $do @return array{ok:bool, why?:string} */
    private static function decide(User $u, AiRun $r, \Closure $do): array
    {
        return DB::transaction(function () use ($u, $r, $do) {
            // المهمّةُ ثم جولاتُها، كترتيب الإغلاق والسحب
            $t = Task::query()->whereKey($r->task_id)->tap(fn ($q) => $q->lockForUpdate())->first();
            $r = AiRun::query()->with('deployment')->whereKey($r->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($t === null || $r->state === 'stopped') return ['ok' => false, 'why' => $t === null ? 'المهمة محذوفة' : (string) ($r->why ?? 'أُنهيت هذه الجولة')];
            if ($r->state !== 'review') return ['ok' => false, 'why' => 'حُسمت هذه المسودة من قبل'];
            if (($no = Drafts::cannotDecide($u, $r)) !== null) return ['ok' => false, 'why' => $no];
            if (hub_is_closed($t->status) || (string) $t->assignee_deployment_id !== $r->deployment_id) return ['ok' => false, 'why' => 'أُغلقت المهمة أو لم تعد مسندة إليه'];
            $do($r, $t);

            return ['ok' => true];
        });
    }
}
