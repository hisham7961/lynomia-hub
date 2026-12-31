<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeploymentVersion;
use App\Models\AiReview;
use App\Models\AiRun;
use App\Models\Employee;
use App\Models\Task;
use App\Models\User;
use App\Support\Access\AccountHands;
use App\Support\Platform\Approvals\ApprovalWords;
use App\Support\Platform\Once;
use App\Support\Platform\Redactor;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * **المراجعةُ المستقلة (E-011).** يراجع المسودةَ إنسانٌ لم يصنعها: ليس المسؤولَ عن الموظف الرقميّ ولا من طلبها ولا من كتب شروطَه ولا مسؤولَ مكتبه،
 * ولا مديرَ أحدِهم ولا تابعَه، ولا حساباً آخرَ لواحدٍ منهم. ولا يراجع موظفٌ رقميٌّ عملَ آخر. والمكتبُ الذي يطلبها لا تُقبل فيه مسودةٌ بلاها.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Quality/{WhoMayReview,ReviewDesk}.php (أُعيدت كتابتُه)
 */
final class Reviews
{
    /** عيبُ المسودة كما يسمّيه من أعادها أو راجعها */
    public const FAULTS = ['figure' => 'رقم خاطئ', 'missing' => 'ناقصة', 'unclear' => 'غير واضحة', 'off_task' => 'ليست المطلوب', 'other' => 'غير ذلك'];

    public const VERDICTS = ['ok' => 'سليمة', 'faults' => 'فيها عيب'];

    public const AUDIT = 'مراجعة مستقلة لناتج موظف رقمي';

    /** أبعدُ ما يُصعد إليه في سلسلة المديرين */
    private const CHAIN = 12;

    public static function ready(): bool
    {
        return SchemaCache::hasTable('ai_reviews') && SchemaCache::hasColumn('ai_offices', 'needs_review');
    }

    public static function of(AiRun $r): ?AiReview
    {
        return self::ready() ? AiReview::query()->where('run_id', $r->id)->oldest('id')->first() : null;
    }

    /** أيطلبها مكتبُ من كتب المسودة؟ */
    public static function needed(AiRun $r): bool
    {
        return self::ready() && (bool) $r->deployment?->office?->needs_review;
    }

    /** لماذا لا يقبلها الآن؟ null = لا تمنعه المراجعة @param AiReview|false|null $v ما كُتب عنها إن كان في اليد */
    public static function waits(User $u, AiRun $r, AiReview|false|null $v = false): ?string
    {
        if (! self::needed($r)) return null;
        if ($v === false) $v = self::of($r);

        return match (true) {
            $v === null => 'تنتظر مراجعة مستقلة قبل قبولها',
            $v->verdict !== 'ok' => 'وجد المراجع فيها عيباً. أعدها أو اسحب المهمة',
            $v->reviewer_id === (string) $u->id => 'راجعتها أنت، فيقبلها غيرك',
            TwoPeople::samePerson($u, [(string) $v->reviewer_id]) !== null => 'راجعها حساب آخر لك، فيقبلها غيرك',
            default => null,
        };
    }

    /** ما بُني على مسودةٍ لم تُجزها مراجعةٌ يطلبها مكتبُها لا يُحكم فيه قبلها @param iterable<AiRun> $runs @return array<string, true> بمعرّف الجولة */
    public static function unchecked(iterable $runs): array
    {
        $runs = collect($runs)->filter(fn (AiRun $r) => $r->state === 'review');
        if ($runs->isEmpty() || ! self::ready()) return [];
        (new \Illuminate\Database\Eloquent\Collection($runs->all()))->loadMissing('deployment.office');
        $runs = $runs->filter(self::needed(...));
        $ok = self::ofMany($runs->pluck('id')->all())->where('verdict', 'ok');

        return $runs->reject(fn (AiRun $r) => $ok->has($r->id))->mapWithKeys(fn (AiRun $r) => [$r->id => true])->all();
    }

    /** @param list<string> $ids @return \Illuminate\Support\Collection<string, AiReview> بمعرّف الجولة */
    public static function ofMany(array $ids): \Illuminate\Support\Collection
    {
        return $ids === [] || ! self::ready() ? collect() : AiReview::query()->tap(fn ($q) => $q->whereIn('run_id', $ids))->latest('id')->get()->keyBy('run_id')->toBase();
    }

    /** من صنع هذه المسودات من الناس، في جولات مهمّتها كلِّها: من أسندها أوّلاً له يدٌ في ما بعدها @param iterable<AiRun> $runs @return array<string, list<string>> بمعرّف الجولة */
    public static function makers(iterable $runs): array
    {
        $runs = collect($runs);
        $all = AiRun::query()->tap(fn ($q) => $q->whereIn('task_id', $runs->pluck('task_id')->unique()->values()))->oldest('number')->oldest('id')->get(['id', 'task_id', 'version_id', 'asked_by'])->groupBy('task_id');
        $versions = AiDeploymentVersion::query()->tap(fn ($q) => $q->whereIn('id', $all->flatten(1)->pluck('version_id')->merge($runs->map(fn (AiRun $r) => $r->deployment?->version_id))->filter()->unique()->values()))->oldest('id')->get()->keyBy('id');
        $wrote = Task::withTrashed()->tap(fn ($q) => $q->whereIn('id', $all->keys()))->pluck('created_by', 'id');

        return $runs->mapWithKeys(function (AiRun $r) use ($all, $versions, $wrote): array {
            $rounds = $all[$r->task_id] ?? collect();
            $terms = $rounds->pluck('version_id')->push($r->deployment?->version_id)->unique()->map(fn ($id) => $versions[(string) $id] ?? null)->filter();
            $ids = [...$rounds->pluck('asked_by')->all(), $r->deployment?->responsible_user_id, $r->deployment?->office?->responsible_user_id, $wrote[$r->task_id] ?? null, ...$terms->pluck('responsible_user_id')->all(), ...$terms->pluck('created_by')->all()];
            $ids = array_values(array_unique(array_filter(array_map(strval(...), $ids))));
            sort($ids);

            return [$r->id => $ids];
        })->all();
    }

    /** أله أن يراجعها؟ يُسأل عن مسودةٍ تنتظر قرارها. null = له @param ?list<string> $makers من `makers` لمن يسأل عن قائمة */
    public static function mayNotReview(User $u, AiRun $r, ?bool $readable = null, ?array $makers = null, Once $once = new Once): ?string
    {
        if (! self::ready() || ! TwoPeople::isPerson($u) || hub_is_client($u) || ! ($readable ?? Drafts::readable($u, $r)) || $once->of('hides:' . $r->deployment_id, fn () => Board::hides($u, $r->deployment))) return 'لا ترى هذه المسودة أو مصادرها';
        $makers ??= self::makers([$r])[$r->id];

        return $once->of('hand:' . implode(',', $makers), fn () => self::hand($u, $makers));
    }

    /** أله أو لحسابٍ آخرَ له يدٌ في عملهم، أو هو مديرُهم أو تابعُهم؟ @param list<string> $makers */
    private static function hand(User $u, array $makers): ?string
    {
        $me = (string) $u->id;
        if (in_array($me, $makers, true)) return 'لك يد في هذا العمل، فيراجعه غيرك';
        // ولا استثناءَ هنا لمالك: من لا يجد مراجعاً يطفئ طلبَها في مكتبه
        if (($one = TwoPeople::samePerson($u, $makers)) !== null) return ApprovalWords::of($one);
        $over = self::above($makers);
        $near = self::linked($me);
        $people = AccountHands::people([$me, ...$near]);
        $mine = [$me, ...array_filter($near, fn (string $id) => TwoPeople::samePerson($u, [$id], $people) !== null)];

        return in_array($me, $over, true) || TwoPeople::samePerson($u, $over) !== null || array_intersect(self::above($mine), $makers) !== [] ? 'أنت مدير أو تابع لمن له يد في هذا العمل، فيراجعه غيرك' : null;
    }

    /** حساباتٌ قد تكون له: من يدخل حسابَه، وما كتب هو كلمتَه @return list<string> */
    private static function linked(string $me): array
    {
        $set = hub_has_col('users', 'password_set_by') ? User::query()->where('password_set_by', $me)->oldest('id')->pluck('id')->all() : [];

        return array_values(array_diff(array_unique(array_map(strval(...), [...AccountHands::of($me, AccountHands::people([$me])), ...$set])), [$me]));
    }

    /** مديرو هؤلاء، صعوداً @param list<string> $people @return list<string> */
    private static function above(array $people): array
    {
        $over = [];
        for ($i = 0; $i < self::CHAIN && $people !== []; $i++) {
            $people = Employee::query()->tap(fn ($q) => $q->whereIn('user_id', $people)->whereNotNull('manager_id'))->pluck('manager_id')->map(strval(...))->unique()->diff($over)->values()->all();
            $over = [...$over, ...$people];
        }

        return $over;
    }

    /** @return array{ok:bool, why?:string} */
    public static function write(User $u, AiRun $r, string $verdict, ?string $fault, string $note): array
    {
        if (($no = self::mayNotReview($u, $r)) !== null) return ['ok' => false, 'why' => $no];
        $note = mb_substr(trim(Redactor::text($note)), 0, 1000);
        if (! isset(self::VERDICTS[$verdict])) return ['ok' => false, 'why' => 'اختر نتيجة المراجعة'];
        if ($verdict === 'faults' && (! isset(self::FAULTS[(string) $fault]) || $note === '')) return ['ok' => false, 'why' => 'اختر نوع العيب واكتب أين هو'];

        return DB::transaction(function () use ($u, $r, $verdict, $fault, $note) {
            // المهمّةُ ثم الجولة، كترتيب القبول
            Task::query()->whereKey($r->task_id)->tap(fn ($q) => $q->lockForUpdate())->first();
            $r = AiRun::query()->with('deployment')->whereKey($r->id)->tap(fn ($q) => $q->lockForUpdate())->firstOrFail();
            if ($r->state !== 'review') return ['ok' => false, 'why' => 'حُسمت هذه المسودة من قبل'];
            if (self::of($r) !== null) return ['ok' => false, 'why' => 'راجعها غيرك من قبل'];
            if (($no = self::mayNotReview($u, $r)) !== null) return ['ok' => false, 'why' => $no];
            AiReview::create(['run_id' => $r->id, 'deployment_id' => $r->deployment_id, 'company_id' => $r->company_id, 'verdict' => $verdict, 'fault' => $verdict === 'faults' ? $fault : null, 'note' => $note === '' ? null : $note, 'reviewer_id' => $u->id, 'reviewed_at' => now()]);
            hub_audit(self::AUDIT, 'tasks', $r->task_id, null, ['after' => ['run' => $r->id, 'round' => $r->number, 'verdict' => $verdict]]);

            return ['ok' => true];
        });
    }

    /** ما يُعرض مع المسودة لمن يقرؤها @param AiReview|false|null $v ما كُتب عنها إن كان في اليد @param ?list<string> $makers من `makers` @return array{needed:bool, verdict:?string, verdict_label:?string, fault:?string, note:?string, by:?string, can:bool, waits:?string} */
    public static function show(User $u, AiRun $r, AiReview|false|null $v = false, ?array $makers = null, Once $once = new Once): array
    {
        if ($v === false) $v = self::of($r);
        $open = $r->state === 'review';

        return ['needed' => self::needed($r), 'verdict' => $v?->verdict, 'verdict_label' => $v === null ? null : self::VERDICTS[$v->verdict] ?? $v->verdict, 'fault' => $v?->fault === null ? null : self::FAULTS[$v->fault] ?? $v->fault, 'note' => $v?->note,
            'by' => $v === null ? null : $once->of('name:' . $v->reviewer_id, fn () => User::withTrashed()->whereKey($v->reviewer_id)->value('name')), 'can' => $open && $v === null && self::mayNotReview($u, $r, true, $makers, $once) === null,
            'waits' => ! $open ? null : ($v?->verdict !== 'ok' ? self::waits($u, $r, $v) : $once->of('waits:' . (self::needed($r) ? $v->reviewer_id : ''), fn () => self::waits($u, $r, $v)))];
    }
}
