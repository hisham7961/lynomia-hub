<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeploymentVersion;
use App\Models\AiReview;
use App\Models\AiRun;
use App\Models\Employee;
use App\Models\Task;
use App\Models\User;
use App\Support\Platform\Approvals\ApprovalWords;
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

    /** لماذا لا يقبلها الآن؟ null = لا تمنعه المراجعة */
    public static function waits(User $u, AiRun $r): ?string
    {
        if (! self::needed($r)) return null;
        $v = self::of($r);

        return match (true) {
            $v === null => 'تنتظر مراجعة مستقلة قبل قبولها',
            $v->verdict !== 'ok' => 'وجد المراجع فيها عيباً. أعدها أو اسحب المهمة',
            $v->reviewer_id === (string) $u->id => 'راجعتها أنت، فيقبلها غيرك',
            default => null,
        };
    }

    /** من صنع هذه المسودة من الناس @return list<string> */
    private static function makers(AiRun $r): array
    {
        $versions = AiDeploymentVersion::query()->tap(fn ($q) => $q->whereIn('id', array_values(array_filter([$r->version_id, $r->deployment?->version_id]))))->oldest('id')->get();

        return array_values(array_unique(array_filter(array_map(strval(...), [$r->asked_by, $r->deployment?->responsible_user_id, $r->deployment?->office?->responsible_user_id, Task::withTrashed()->whereKey($r->task_id)->value('created_by'),
            ...$versions->pluck('responsible_user_id')->all(), ...$versions->pluck('created_by')->all()]))));
    }

    /** أله أن يراجعها؟ يُسأل عن مسودةٍ تنتظر قرارها. null = له */
    public static function mayNotReview(User $u, AiRun $r, ?bool $readable = null): ?string
    {
        if (! self::ready() || ! TwoPeople::isPerson($u) || hub_is_client($u) || ! ($readable ?? Drafts::readable($u, $r)) || Board::hides($u, $r->deployment)) return 'لا ترى هذه المسودة أو مصادرها';
        $makers = self::makers($r);
        if (in_array((string) $u->id, $makers, true)) return 'لك يد في هذا العمل، فيراجعه غيرك';
        // ولا استثناءَ هنا لمالك: من لا يجد مراجعاً يطفئ طلبَها في مكتبه
        if (($one = TwoPeople::samePerson($u, $makers)) !== null) return ApprovalWords::of($one);

        return self::over([(string) $u->id], $makers) || self::over($makers, [(string) $u->id]) ? 'أنت مدير أو تابع لمن له يد في هذا العمل، فيراجعه غيرك' : null;
    }

    /** أفي مديري هؤلاء، صعوداً، واحدٌ من أولئك؟ @param list<string> $people @param list<string> $among */
    private static function over(array $people, array $among): bool
    {
        $seen = [];
        for ($i = 0; $i < self::CHAIN && $people !== []; $i++) {
            $seen = [...$seen, ...$people];
            $people = Employee::query()->tap(fn ($q) => $q->whereIn('user_id', $people))->whereNotNull('manager_id')->pluck('manager_id')->map(strval(...))->unique()->diff($seen)->values()->all();
            if (array_intersect($people, $among) !== []) return true;
        }

        return false;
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

    /** ما يُعرض مع المسودة لمن يقرؤها @return array{needed:bool, verdict:?string, verdict_label:?string, fault:?string, note:?string, by:?string, can:bool, waits:?string} */
    public static function show(User $u, AiRun $r): array
    {
        $v = self::of($r);
        $open = $r->state === 'review';

        return ['needed' => self::needed($r), 'verdict' => $v?->verdict, 'verdict_label' => $v === null ? null : self::VERDICTS[$v->verdict] ?? $v->verdict, 'fault' => $v?->fault === null ? null : self::FAULTS[$v->fault] ?? $v->fault, 'note' => $v?->note,
            'by' => $v === null ? null : User::withTrashed()->whereKey($v->reviewer_id)->value('name'), 'can' => $open && $v === null && self::mayNotReview($u, $r, true) === null, 'waits' => $open ? self::waits($u, $r) : null];
    }
}
