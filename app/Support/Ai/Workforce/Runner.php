<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\AiRunStep;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\Legal\RuleStamp;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Platform\BusinessDate;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * **العاملُ المجدول: خطوةً خطوةً، بعقد إيجار، والحكمُ قبل كلِّ خطوة.**
 *
 * الخطوةُ تُكتب قبل أن تقع ثم تقع خارج المعاملة ثم يُحفظ ناتجُها إن بقي العقد. فعاملٌ مات في منتصفها يترك صفّاً `running`:
 * قراءةٌ تُعاد لأنها بلا كلفةٍ ولا أثر، ونداءٌ مدفوعٌ وصل البوّابةَ لا يُعاد وحدَه — تقف الجولةُ ويقرّر إنسان.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Work/{RunCarrier,RunBook,OrderRunner}.php
 */
final class Runner
{
    public const MAX_THINKS = 5;

    public const MAX_READS = 6;

    public const MAX_RESTS = 6;

    public const REST_MINUTES = 10;

    /** دورتُه الذاتيّةُ لا تبدأ قبل هذه الساعة بتوقيت العمل */
    public const OWN_ROUND_HOUR = 7;

    /** جولةٌ غيّرنا نحن حالَها إلى ما ينتظر إنساناً — يُشعَر بها بعد أن تثبت المعاملة */
    private static ?string $waits = null;

    /** @return array{started:int, worked:int} */
    public static function tick(int $seconds = 50): array
    {
        $end = microtime(true) + $seconds;
        Orders::sweep();
        $started = self::startDue() + Heard::goOver();
        self::recover();
        self::resumeHeld();
        $worked = 0;
        while (microtime(true) < $end && ($got = self::claim()) !== null) {
            $worked++;
            while (self::step($got['run'], $got['lease'])) if (microtime(true) >= $end) {
                self::release($got['run'], $got['lease']);
                break;
            }
        }

        return ['started' => $started, 'worked' => $worked];
    }

    /** أطولُ من أطول نداءٍ ممكنٍ في خطوةٍ واحدة */
    private static function until(): \Carbon\CarbonInterface
    {
        $t = AiGateway::timeouts();

        return now()->addSeconds(($t['read'] + $t['connect']) * Mind::MAX_CALLS + 120);
    }

    // ── من يعمل على ماذا ──

    /**
     * جولةٌ واحدةٌ بعقدِ إيجارها، ولا جولتان لموظفٍ واحدٍ معاً. وفي الثانية نفسها ما طلبه إنسانٌ (`person`) قبل ما بدأه مسارٌ (`rule`) أو بدأه بنفسه (`self`)
     *
     * @return array{run:string, lease:string}|null
     */
    public static function claim(): ?array
    {
        $ready = AiRun::query()->where('state', 'queued')->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', now()))
            ->oldest('created_at')->oldest('came_from')->oldest('id')->tap(fn ($q) => $q->limit(50))->get(['id', 'deployment_id']);
        foreach ($ready as $r) {
            $lease = (string) Str::uuid();
            $won = DB::transaction(function () use ($r, $lease): bool {
                AiDeployment::query()->whereKey($r->deployment_id)->tap(fn ($q) => $q->lockForUpdate())->first(['id']);
                if (AiRun::query()->where('deployment_id', $r->deployment_id)->where('state', 'running')->exists()) return false;

                return AiRun::query()->whereKey($r->id)->where('state', 'queued')->update(['state' => 'running', 'why' => null, 'lease' => $lease, 'lease_until' => self::until(), 'updated_at' => now()]) === 1;
            });
            if ($won) return ['run' => (string) $r->id, 'lease' => $lease];
        }

        return null;
    }

    private static function release(string $runId, string $lease): void
    {
        AiRun::query()->whereKey($runId)->where('state', 'running')->where('lease', $lease)->update(['state' => 'queued', 'lease' => null, 'lease_until' => null, 'updated_at' => now()]);
    }

    /** عقدٌ انتهى وصاحبُه لم يعد: الجولةُ تعود إلى الصفّ بخطواتها كما تركها */
    public static function recover(): int
    {
        return AiRun::query()->where('state', 'running')->where('lease_until', '<', now())
            ->update(['state' => 'queued', 'lease' => null, 'lease_until' => null, 'updated_at' => now()]);
    }

    /** رُفع الإيقافُ أو فُعّلت القدرة: يعود إلى الصفّ. ومن بقي موقوفاً يبقى */
    public static function resumeHeld(): int
    {
        $n = 0;
        foreach (AiRun::query()->where('state', 'held')->oldest('created_at')->oldest('id')->tap(fn ($q) => $q->limit(200))->get(['id', 'deployment_id']) as $r) {
            if (Judge::of((string) $r->deployment_id, Acts::DRAFT)->pauses()) continue;
            $n += AiRun::query()->whereKey($r->id)->where('state', 'held')->update(['state' => 'queued', 'why' => null, 'updated_at' => now()]);
        }

        return $n;
    }

    // ── دورتُه في موعدها (المستوى الثالث) ──

    public static function startDue(): int
    {
        if (BusinessDate::now()->hour < self::OWN_ROUND_HOUR) return 0;
        $n = 0;
        foreach (AiDeployment::query()->where('state', 'active')->oldest('id')->with('version')->get() as $d) {
            $cadence = $d->version?->cadence;
            $role = Roles::get($d->role_key);
            if ($cadence === null || $role === null || ! Judge::of($d->id, Acts::OWN_ROUND)->ok()) continue;
            $day = $cadence === 'weekly' ? BusinessDate::now()->startOfWeek(\Carbon\CarbonInterface::SUNDAY)->toDateString() : BusinessDate::today();
            $key = $cadence . ':' . $day;
            if (AiRun::query()->where('deployment_id', $d->id)->where('period_key', $key)->exists()) continue;
            // ما بدأه ولم يُغلق (ولو أُعيد إليه بجولةٍ جديدة): لا تتراكم فوقه أخرى. إلا دورةً تعذّرت في موعدٍ سابق، فتحلّ هذه محلّها
            $mine = AiRun::query()->where('deployment_id', $d->id)->where('came_from', 'self')->select('task_id');
            $open = AiRun::query()->where('deployment_id', $d->id)->tap(fn ($q) => $q->whereIn('task_id', $mine)->whereIn('state', AiRun::OPEN))->oldest('id')->get();
            $failed = $open->where('state', 'blocked')->where('came_from', 'self');
            if ($open->count() > $failed->count()) continue;
            try {
                DB::transaction(function () use ($d, $role, $key, $day, $failed) {
                    foreach ($failed as $r) self::drop($r, 'حلّت محلها دورة ' . $day);
                    $t = new Task(['title' => $role['round'] . ' — ' . $day, 'status' => 'جديدة', 'priority' => 'متوسطة', 'company_id' => $d->company_id,
                        'description' => 'دورة بدأها «' . $d->name . '» (موظف رقمي) في موعدها.']);
                    $t->forceFill(['assignee_deployment_id' => $d->id])->save();
                    AiRun::create(['task_id' => $t->id, 'deployment_id' => $d->id, 'version_id' => $d->version_id, 'company_id' => $d->company_id, 'number' => 1, 'came_from' => 'self', 'period_key' => $key, 'state' => 'queued']);
                });
                $n++;
            } catch (UniqueConstraintViolationException) {
                // بدأها عاملٌ آخرُ في اللحظة نفسها، ومهمّتُنا تراجعت مع معاملتها
            }
        }

        return $n;
    }

    /**
     * من له دورةٌ لم تُغلق فلا تبدأ فوقها أخرى: شرطُ `startDue` نفسُه، لمن يعرض ما يبدأ غداً
     *
     * @param  list<string>  $ids
     * @return array<string, bool>
     */
    public static function unfinishedRounds(array $ids): array
    {
        if ($ids === []) return [];
        $mine = AiRun::query()->tap(fn ($q) => $q->whereIn('deployment_id', $ids))->where('came_from', 'self')->select('task_id');

        return AiRun::query()->tap(fn ($q) => $q->whereIn('deployment_id', $ids)->whereIn('task_id', $mine)->whereIn('state', AiRun::OPEN))
            ->where(fn ($q) => $q->where('state', '!=', 'blocked')->orWhere('came_from', '!=', 'self'))->pluck('deployment_id')->unique()->mapWithKeys(fn ($id) => [(string) $id => true])->all();
    }

    /** دورةٌ لا مسودةَ لها: تُنهى هي ومهمّتُها التي أنشأها بنفسه، فلا تبقى على اللوحة بطاقةٌ لا عمل فيها */
    private static function drop(AiRun $r, string $why): void
    {
        Orders::close($r, $why);
        $t = Task::query()->find($r->task_id);
        if ($t !== null && ! hub_is_closed($t->status)) $t->forceFill(['status' => 'ملغاة'])->save();
    }

    // ── الخطوة ──

    /** خطوةٌ واحدة. `false` = لا شيء بعدها لهذا العقد */
    public static function step(string $runId, string $lease): bool
    {
        $todo = DB::transaction(fn () => self::open($runId, $lease));
        if ($todo === null) {
            self::tell($runId);

            return false;
        }
        if ($todo === true) return true;

        [$run, $step, $as, $task, $d, $steps] = $todo;
        $said = null;
        if ($step->kind === 'read') {
            $r = AskToolRegistry::current()->run((string) $step->skill, (array) $step->args, $as);
            $done = ['state' => 'done', 'result' => $r, 'why' => $r['ok'] ? null : mb_substr((string) $r['error'], 0, 300)];
        } elseif ($step->kind === 'propose') {
            $done = self::propose($run, $d);
        } else {
            $last = $steps->where('kind', 'think')->where('state', 'done')->count() >= self::MAX_THINKS - 1;
            $said = Mind::think($step, $run, $task, $d, $d->version ?? throw new \LogicException('بلا نسخة'), $as, $steps, $last);
            $done = $said['ok'] ? ['state' => 'done', 'result' => $said['said']] : ['state' => 'failed', 'why' => mb_substr($said['why'], 0, 300)];
        }

        $on = DB::transaction(function () use ($run, $step, $lease, $done, $said): bool {
            $r = self::mine($run->id, $lease);
            if ($r === null) return false;   // انتهى العقدُ وأخذها غيرُنا: ناتجُنا لا يُكتب فوق عمله
            $step->forceFill($done + ['done_at' => now()])->save();
            if ($said === null || $said['ok']) return true;
            // ما له موعدٌ (سقفٌ يُفتح غداً) ينتظره، ولا يُحسب من تعثّر المزوّد
            $due = $said['until'] ?? null;
            $rest = $said['rest'] && ($due !== null || $r->rests < self::MAX_RESTS);
            $r->forceFill(['state' => $rest ? 'queued' : 'blocked', 'why' => mb_substr($said['why'], 0, 300), 'rests' => $r->rests + ($due === null ? 1 : 0),
                'not_before' => $rest ? ($due ?? now()->addMinutes(self::REST_MINUTES)) : null, 'lease' => null, 'lease_until' => null])->save();
            self::$waits = $r->id;

            return false;
        });
        if (! $on) self::tell($runId);

        return $on;
    }

    private static function mine(string $runId, string $lease): ?AiRun
    {
        $r = AiRun::query()->whereKey($runId)->tap(fn ($q) => $q->lockForUpdate())->first();

        return $r !== null && $r->state === 'running' && $r->lease === $lease ? $r : null;
    }

    /**
     * يحكم ثم يكتب الخطوةَ التالية. null = وقفت الجولة أو انتهت، true = سُجّل ردُّ فعلٍ ولم يقع شيء.
     *
     * @return array{0:AiRun, 1:AiRunStep, 2:User, 3:Task, 4:AiDeployment, 5:Collection<int, AiRunStep>}|true|null
     */
    private static function open(string $runId, string $lease): array|true|null
    {
        $run = self::mine($runId, $lease);
        if ($run === null) return null;
        $task = Task::query()->find($run->task_id);
        if ($task === null || hub_is_closed($task->status) || (string) $task->assignee_deployment_id !== $run->deployment_id || (string) $task->company_id !== $run->company_id) {
            return self::end($run, 'stopped', 'أُغلقت المهمة أو لم تعد مسندة إليه');
        }
        $d = AiDeployment::query()->with(['version', 'company'])->find($run->deployment_id);
        /** @var Collection<int, AiRunStep> $steps */
        $steps = $run->steps()->get();
        $last = $steps->last();

        // عاملٌ مات في منتصف خطوة
        $again = null;
        if ($last !== null && $last->state === 'running') {
            if ($last->kind === 'think' && Money::called($last->id)) {
                $last->forceFill(['state' => 'unclear', 'why' => 'انقطع العمل ولم يُعرف ردّ النموذج', 'done_at' => now()])->save();

                return self::end($run, 'blocked', 'انقطع العمل أثناء نداء مدفوع. لم يُعد النداء وحده — شغّله من جديد إن أردت');
            }
            $again = $last;
            $steps = $steps->slice(0, -1)->values();
        }

        $role = $d === null ? null : Roles::get($d->role_key);
        $v = $d?->version;
        $voice = Voices::ofTask((string) $task->id);
        $plan = $role === null || $v === null ? [] : array_values(array_filter($voice !== null ? Voices::reads($voice, $role['plan']) : Plans::readsOf((string) $task->id, $run->deployment_id) ?? $role['plan'], fn (array $p) => in_array($p[0], (array) $v->skills, true)));
        // ما اعتُمد له من المعرفة يُقرأ بعد أرقامه، إن كان في شروطه وفيه شيء
        if ($plan !== [] && $v !== null && $d !== null && in_array(OfficeKnowledge::SKILL, (array) $v->skills, true) && ($him = Acting::of($v, $run->company_id)) !== null && OfficeKnowledge::readable($him, OfficeKnowledge::inForce($run->company_id, $d->office_id)->pluck('article_id')) !== []) $plan[] = [OfficeKnowledge::SKILL, []];
        $next = $again !== null ? ['kind' => $again->kind, 'act' => $again->act, 'skill' => $again->skill, 'args' => (array) $again->args]
            : self::next($steps, $plan);
        // أرقامُ يومٍ سابقٍ (إيقافٌ أو انتظارٌ طال) لا يُدفع لنموذجٍ ليكتب منها اليوم: تُقرأ من جديد
        if (($next['kind'] ?? null) === 'think' && Readings::old($steps)) {
            AiRunStep::query()->where('run_id', $run->id)->tap(fn ($q) => $q->whereNotIn('state', ['unclear', 'failed']))->update(['state' => 'failed', 'result' => null, 'why' => 'قُرئت في يوم سابق، فأُعيدت القراءة', 'updated_at' => now()]);
            [$again, $steps] = [null, $steps->take(0)];
            $next = self::next($steps, $plan);
        }
        // رأيٌ في ما لم يُقرأ ليس رأياً
        if ($voice !== null && ($next['kind'] ?? null) === 'think' && ! $steps->contains(fn (AiRunStep $s) => $s->skill === Voices::skillOf($voice) && $s->state === 'done' && ($s->result['ok'] ?? false))) $next = ['stop' => 'لا يقرأ الآن السجل الذي سُئل عنه'];
        if (isset($next['stop'])) return self::end($run, 'blocked', $next['stop']);

        $j = Judge::of($run->deployment_id, $next['act'], $next['skill'] ?? null, $run);
        // فعلٌ سمّاه النموذجُ بغير شكله لا يقع ولو جاز مثلُه
        if ($j->ok() && $next['kind'] === 'act') $j = Verdict::no('unknown_act', 'اطلبه بالشكل المذكور وحده');
        if (! $j->ok()) {
            if ($j->pauses()) return self::end($run, 'held', $j->why);
            if (! $j->onlyThisAct() || $next['kind'] === 'finish') return self::end($run, 'blocked', $j->why);
            // ما طلبه النموذجُ وحدَه: يُكتب ردُّه باسمه ويُكمل بما يجوز
            $row = ['state' => 'refused', 'why' => mb_substr($j->why, 0, 300), 'done_at' => now()];
            $again !== null ? $again->forceFill($row)->save() : self::write($run, $steps, $next, $v?->id, $row);

            return true;
        }
        if ($d !== null && ($no = Mandates::take($run, $d)) !== null) return self::end($run, 'blocked', $no);
        $as = $v === null ? null : Acting::of($v, $run->company_id);
        if ($as === null || $d === null) return self::end($run, 'blocked', 'لا نسخة شروط معتمدة سارية');
        // مهارةٌ نُزعت بعد أن قرأ بها: ما قُرئ بها لا يُكمل به
        $lost = $steps->where('kind', 'read')->where('state', 'done')->pluck('skill')->diff((array) $v->skills)->unique();
        $stopped = $steps->where('kind', 'read')->where('state', 'done')->pluck('skill')->intersect(SkillBook::stopped($run->company_id))->unique();
        if ($next['kind'] !== 'read' && $stopped->isNotEmpty()) return self::end($run, 'blocked', 'أُوقفت مهارة قرأ بها في هذه الجولة: ' . $stopped->map(fn ($s) => Roles::skill((string) $s))->implode('، ') . '. أعد تشغيله ليبدأ بغيرها');
        if ($next['kind'] !== 'read' && $lost->isNotEmpty()) return self::end($run, 'blocked', 'نُزعت من شروطه مهارة قرأ بها في هذه الجولة: ' . $lost->map(fn ($s) => Roles::skill((string) $s))->implode('، ') . '. أعد تشغيله ليبدأ بشروطه السارية');
        // ما قُرئ قبل دقائق لا يُبنى عليه إن لم يعد للمسؤول أن يراه
        if ($next['kind'] !== 'read' && ! Drafts::sourcesVisible($as, AskMemory::sourcesOf($as, Mind::context($steps)->sources()))) return self::end($run, 'blocked', 'ما قُرئ في هذه الجولة سُحب أو تغيّر، أو لم يعد الشخص المسؤول يراه');
        if ($next['kind'] === 'finish') return self::finish($run, $steps, $as);
        if ($next['kind'] === 'think' && $run->came_from === 'self' && ! $steps->contains('kind', 'think') && self::saidBefore($run, $steps)) {
            self::drop($run, 'لم يتغير ما يقرؤه منذ مسودته السابقة، وهي أو اقتراحها ينتظر قراراً، فلم يكتب أخرى');

            return null;
        }

        $run->forceFill(['version_id' => $v->id, 'lease_until' => self::until()])->save();
        if ($steps->isEmpty() && in_array($task->status, [null, '', 'جديدة'], true)) $task->forceFill(['status' => 'قيد التنفيذ'])->save();
        $step = $again ?? self::write($run, $steps, $next, $v->id);

        return [$run, $step, $as, $task, $d, $steps];
    }

    /** @param Collection<int, AiRunStep> $steps @param array<string, mixed> $next @param array<string, mixed> $row */
    private static function write(AiRun $run, Collection $steps, array $next, ?string $versionId, array $row = []): AiRunStep
    {
        return AiRunStep::create($row + ['run_id' => $run->id, 'position' => ((int) AiRunStep::query()->where('run_id', $run->id)->max('position')) + 1, 'kind' => $next['kind'], 'act' => mb_substr((string) $next['act'], 0, 40),
            'skill' => ($next['skill'] ?? '') === '' ? null : $next['skill'], 'args' => ($next['args'] ?? []) === [] ? null : $next['args'], 'state' => 'running', 'version_id' => $versionId, 'started_at' => now()]);
    }

    /**
     * ماذا بعدُ؟ قراءاتُ الدور أوّلاً، ثم ما طلبه النموذج، ثم الاقتراحُ إن اقترح، ثم المسودة إلى إنسان.
     *
     * @param  Collection<int, AiRunStep>  $all
     * @param  list<array{0:string, 1:array<string, string>}>  $plan
     * @return array<string, mixed>
     */
    private static function next(Collection $all, array $plan): array
    {
        $steps = $all->whereNotIn('state', ['failed', 'unclear'])->values();
        $think = ['kind' => 'think', 'act' => Acts::DRAFT];
        $n = $steps->count();
        if ($n < count($plan) && ! $steps->contains('kind', 'think')) return ['kind' => 'read', 'act' => Acts::READ, 'skill' => $plan[$n][0], 'args' => $plan[$n][1]];

        $reads = $steps->where('kind', 'read');
        // لا شيء يُقرأ: لا يُدفع لنموذجٍ ليقول إنه لا يعلم
        if (! $reads->contains(fn (AiRunStep $s) => $s->skill !== OfficeKnowledge::SKILL && $s->state === 'done' && ($s->result['ok'] ?? false))) {
            $why = $reads->pluck('why')->filter()->unique()->implode('؛ ');

            return ['stop' => mb_substr('لا رقم متاح يعمل عليه الآن' . ($why === '' ? '' : ': ' . $why), 0, 300)];
        }

        $last = $steps->last();
        $thinks = $steps->where('kind', 'think')->count();
        $said = $last->kind === 'think' ? (array) $last->result : [];
        if (($said['act'] ?? null) === 'draft') return ['kind' => ($said['followup'] ?? null) === null ? 'finish' : 'propose', 'act' => ($said['followup'] ?? null) === null ? Acts::DRAFT : Acts::PROPOSE];
        if ($last->kind === 'propose') return ['kind' => 'finish', 'act' => Acts::DRAFT];
        if ($thinks >= self::MAX_THINKS) return ['stop' => 'لم يصل إلى مسودة مقبولة في الجولة'];
        if (($said['act'] ?? null) === 'other') return ['kind' => 'act', 'act' => (string) $said['name']];
        if (($said['act'] ?? null) === 'read') {
            return $reads->count() >= self::MAX_READS ? $think : ['kind' => 'read', 'act' => Acts::READ, 'skill' => (string) $said['skill'], 'args' => (array) $said['args']];
        }

        return $think;
    }

    /** أكتب من هذه القراءات نفسِها مسودةً ما زال أمرُها معلّقاً؟ @param Collection<int, AiRunStep> $steps */
    private static function saidBefore(AiRun $run, Collection $steps): bool
    {
        $last = AiRun::query()->where('deployment_id', $run->deployment_id)->tap(fn ($q) => $q->whereKeyNot($run->id)->whereNotNull('read_digest'))->latest('finished_at')->latest('id')->first();
        if ($last === null || $last->read_digest !== Readings::digest($steps)) return false;

        return $last->state === 'review' || ($last->state === 'accepted' && AiProposal::query()->where('kind', FollowUp::KIND)->where('record_id', $last->task_id)->where('status', 'open')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()))->exists());
    }

    /** الاقتراحُ عبر الطابور القائم وحدَه: لا مهمّةَ تُنشأ هنا @return array<string, mixed> */
    private static function propose(AiRun $run, AiDeployment $d): array
    {
        $draft = $run->steps()->where('kind', 'think')->where('state', 'done')->get()->last();
        $f = (array) ($draft?->result['followup'] ?? []);
        $r = FollowUp::propose($run, (string) ($f['title'] ?? ''), (string) ($f['why'] ?? ''), $d->name);

        return $r['ok'] ? ['state' => 'done'] : ['state' => 'refused', 'why' => mb_substr((string) ($r['why'] ?? ''), 0, 300)];
    }

    /** المسودةُ إلى إنسان، وما قُرئ يُمحى ويبقى مصدرُه @param Collection<int, AiRunStep> $steps */
    private static function finish(AiRun $run, Collection $steps, User $as): null
    {
        $said = (array) ($steps->where('kind', 'think')->where('state', 'done')->last()->result ?? []);
        // اقتراحٌ لم يُفتح يُقال مع المسودة، ومعه عنوانُه: لا يسقط ما كتبه بلا كلمة
        $no = $steps->where('kind', 'propose')->last();
        $lost = $no?->state === 'refused' ? ' اقترح متابعة «' . mb_substr((string) ($said['followup']['title'] ?? ''), 0, 90) . '» ولم تُعرض: ' . $no->why . '.' : '';
        // والسطرُ محدود: يقصر ما قبله ولا يسقط هو
        $caveat = trim(Str::limit((string) ($said['caveat'] ?? ''), max(0, 299 - mb_strlen($lost)), '…') . $lost);
        // سندُ الأحكام القانونية يكتبه الخادمُ كما في «اسأل Hub»، لا النموذج
        $under = RuleStamp::under(Mind::context($steps)->sources());
        $run->forceFill(['state' => 'review', 'result' => (string) $said['text'] . ($under === null ? '' : "\n\n" . $under), 'caveat' => $caveat === '' ? null : mb_substr($caveat, 0, 300), 'read_digest' => Readings::digest($steps), 'figures_until' => Readings::until($steps), 'result_sources' => AskMemory::sourcesOf($as, Mind::context($steps)->sources()),
            'finished_at' => now(), 'why' => null, 'lease' => null, 'lease_until' => null])->save();
        AiRunStep::query()->where('run_id', $run->id)->update(['result' => null]);
        self::$waits = $run->id;

        return null;
    }

    private static function end(AiRun $run, string $state, string $why): null
    {
        self::$waits = $run->id;
        $run->forceFill(['state' => $state, 'why' => mb_substr($why, 0, 300), 'lease' => null, 'lease_until' => null] + ($state === 'stopped' ? ['finished_at' => now()] : []))->save();
        if ($state === 'stopped') AiRunStep::query()->where('run_id', $run->id)->update(['result' => null]);

        return null;
    }

    /** إشعارٌ واحدٌ حين ينتظر العملُ إنساناً: لمن طلبه ولمن يُسأل عنه */
    private static function tell(string $runId): void
    {
        $ours = self::$waits === $runId;
        self::$waits = null;
        $run = $ours ? AiRun::query()->with('deployment')->find($runId) : null;
        if ($run === null || $run->deployment === null || ! in_array($run->state, ['review', 'blocked'], true)) return;
        $who = '«' . $run->deployment->name . '» (موظف رقمي)';
        foreach (User::query()->tap(fn ($q) => $q->whereIn('id', array_unique(array_filter([$run->asked_by, $run->deployment->responsible_user_id]))))->oldest('id')->get() as $u) {
            // «قرارك» لمن يملكه وحدَه. وغيرُه يُقال له ما حدث لا ما ليس بيده
            $text = $run->state === 'review'
                ? (Drafts::cannotDecide($u, $run) === null ? '📝 مسودة من ' . $who . (Reviews::needed($run) ? ' تنتظر مراجعة مستقلة ثم قرارك' : ' تنتظر قرارك') : '📝 كتب ' . $who . ' مسودة، ويقرر فيها من يرى مصادرها ويعدّل المهام')
                : (Door::runs($u, $run->deployment) ? '⚠️ توقف عمل ' . $who . ' ويحتاجك' : '⚠️ توقف عمل ' . $who . '، ويعيد تشغيله المسؤول عنه');
            hub_notify((string) $u->id, 'workforce', $text, 'tasks', $run->task_id);
        }
    }
}
