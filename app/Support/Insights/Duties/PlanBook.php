<?php

namespace App\Support\Insights\Duties;

use App\Support\Platform\Modules\FieldMask;
use App\Models\ContinuityExercise;
use App\Models\Policy;
use App\Models\Task;
use App\Models\User;
use App\Models\WrittenVersion;
use App\Support\Ops\Remediation;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\RecordCompany;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Continuity/{Plans,Exercises}.php
 *
 * **خططُ استمرارية شركةٍ وهل تمرّنت.** الخطّةُ نسخةٌ معتمدةٌ (`Written`) تقول ما تغطّيه وزمنَ تعافيها وما تعتمد عليه من
 * سجلّ `deps`. ومدّةُ التمرين يكتبها صاحبُها، وتُعدّ من آخر تمرينٍ أو من اعتماد الخطّة. تمرينٌ على الطاولة لا زمنَ له.
 */
final class PlanBook
{
    public const FEATURE = 'continuity.plans';

    public const KINDS = ['tabletop' => 'على الطاولة', 'restore' => 'استعادة جزئية', 'full' => 'تمرين كامل'];

    public const OUTCOMES = ['passed' => 'نجح', 'partly' => 'نجح جزئيّاً', 'failed' => 'لم ينجح'];

    public const STATES = ['late' => 'لم تُتمرَّن في مدّتها', 'failed' => 'آخر تمرينٍ لم ينجح', 'draft' => 'لم تُعتمد', 'soon' => 'تمرينها قريب', 'untried' => 'لم تُتمرَّن بعد', 'ok' => 'تمرّنت في مدّتها'];

    public const TONES = ['late' => 'bad', 'failed' => 'bad', 'draft' => 'wn', 'soon' => 'wn', 'untried' => '', 'ok' => 'ok'];

    private const NEAR = 14;

    /** @param list<string>|null $only @return list<string> */
    public static function companies(?User $u, ?array $only = null): array
    {
        if ($u === null || hub_is_client($u) || ! hub_can($u, 'policies', 'v') || FieldMask::hidden('policies', ['cat', 'status'], $u)) return [];   // وجودُ السياسة هنا يقول تصنيفَها وحالتَها
        $mine = hub_company_ids($u);

        return CompanyFeatures::onlyEnabled(self::FEATURE, $only === null ? $mine : ($mine === null ? $only : array_values(array_intersect($only, $mine))));
    }

    /** @return list<array<string, mixed>> */
    public static function forCompany(string $companyId): array
    {
        return self::rows(Policy::query()->where('company_id', $companyId), null);
    }

    /** @return list<array<string, mixed>> */
    public static function forReader(User $u, string $companyId): array
    {
        return self::companies($u, [$companyId]) === [] ? [] : self::rows(hub_scope(Policy::query(), 'policies', $u)->where('company_id', $companyId), $u);
    }

    /** @return array<string, mixed>|null */
    public static function one(User $u, Policy $p): ?array
    {
        return $p->cat !== Written::PLAN || $p->company_id === null || self::companies($u, [(string) $p->company_id]) === [] ? null
            : (self::rows(hub_scope(Policy::query(), 'policies', $u)->whereKey($p->getKey()), $u)[0] ?? null);
    }

    /** @param \Illuminate\Database\Eloquent\Builder<Policy> $q @return list<array<string, mixed>> */
    private static function rows($q, ?User $u): array
    {
        $plans = $q->where('cat', Written::PLAN)->where(fn ($w) => $w->whereNull('status')->orWhere('status', '!=', 'مؤرشفة'))->orderBy('id')->get();
        $ids = $plans->pluck('id')->all();
        $live = WrittenVersion::where('module', Policy::MODULE)->whereIn('record_id', $ids)->where('state', 'in_force')->orderBy('id')->get()->keyBy('record_id');
        $played = ContinuityExercise::whereIn('policy_id', $ids)->orderBy('day')->orderBy('created_at')->orderBy('id')->get()->keyBy('policy_id'); // الأخيرُ يبقى
        $needs = $live->flatMap(fn (WrittenVersion $v) => (array) ($v->facts['deps'] ?? []))->unique()->values()->all();
        $deps = $needs === [] || ($u !== null && ! hub_can($u, 'deps', 'v')) ? collect()
            : ($u === null ? DB::table('dependencies')->whereNull('deleted_at') : hub_scope(DB::table('dependencies')->whereNull('deleted_at'), 'deps', $u))->whereIn('id', $needs)->orderBy('id')->get()->keyBy('id');
        $see = fn (string $f) => $u === null || hub_field_mode($u, 'deps', $f) !== 'hide';
        $own = fn (string $f) => $u === null || hub_field_mode($u, 'policies', $f) !== 'hide';
        $words = $own('body');
        $out = [];
        foreach ($plans as $p) {
            $v = $live[$p->id] ?? null;
            $f = (array) ($v->facts ?? []);
            $last = $played->get($p->id);
            $from = $last->day ?? $v?->approved_at;
            $due = $v === null || blank($f['every_days'] ?? null) || $from === null ? null : CarbonImmutable::parse($from->toDateString())->addDays((int) $f['every_days']);
            $days = $due === null ? null : (int) CarbonImmutable::today()->diffInDays($due, false);
            $state = match (true) {
                $v === null => 'draft',
                $days !== null && $days < 0 => 'late',
                $last !== null && $last->outcome === 'failed' => 'failed',
                $days !== null && $days <= self::NEAR => 'soon',
                // معتمدةٌ في مهلتها ولم يُثبت تمرينٌ أنّها تعمل
                $last === null => 'untried',
                default => 'ok',
            };
            $rto = $words && isset($f['rto_hours']) ? (int) $f['rto_hours'] : null;
            $on = [];
            foreach ((array) ($f['deps'] ?? []) as $id) {
                if (! isset($deps[$id])) continue;
                $d = $deps[$id];
                $hours = $see('rtoHours') && $d->rto_hours !== null ? (int) $d->rto_hours : null;
                // زمنٌ محجوبٌ، للخطّة أو لما تعتمد عليه، لا يُقاس به: `null` لا «ليست أبطأ»
                $on[] = ['id' => (string) $d->id, 'title' => $see('title') ? (string) $d->title : 'اعتماديةٌ عنوانُها محجوبٌ عنك', 'rto_hours' => $hours, 'slower' => $words && $see('rtoHours') ? $rto !== null && $hours !== null && $hours > $rto : null];
            }
            $out[] = ['key' => 'policies:' . $p->id, 'module' => 'policies', 'id' => (string) $p->id, 'title' => $own('title') ? (string) $p->title : 'خطّةٌ عنوانُها محجوبٌ عنك', 'state' => $state, 'owner_id' => $own('ownerId') ? ($p->owner_id ?: null) : null,
                'version' => $v?->number, 'covers' => $words ? ($f['covers'] ?? null) : null, 'rto_hours' => $rto, 'rpo_hours' => $words && isset($f['rpo_hours']) ? (int) $f['rpo_hours'] : null, 'every_days' => isset($f['every_days']) ? (int) $f['every_days'] : null,
                'deps' => $on, 'deps_hidden' => count((array) ($f['deps'] ?? [])) - count($on), 'slower' => $words && ($on === [] || $see('rtoHours')) ? count(array_filter($on, fn (array $x) => $x['slower'])) : null,
                'due' => $due?->toDateString(), 'days' => $days,
                'last' => $last === null ? null : self::shape($last, $rto, $words)];
        }
        $rank = array_flip(array_keys(self::STATES));
        usort($out, fn (array $a, array $b) => [$rank[$a['state']], $a['due'] ?? '9999', $a['id']] <=> [$rank[$b['state']], $b['due'] ?? '9999', $b['id']]);

        return $out;
    }

    /** تمرينٌ كما يُعرض، وهل عاد العملُ في زمن الخطّة لمن يقرأ نصَّها @return array<string, mixed> */
    public static function shape(ContinuityExercise $e, ?int $rtoHours, bool $words = true): array
    {
        return ['id' => (string) $e->id, 'day' => $e->day->toDateString(), 'kind' => $e->kind, 'kind_label' => self::KINDS[$e->kind], 'outcome' => $e->outcome, 'outcome_label' => self::OUTCOMES[$e->outcome],
            'took_minutes' => $e->took_minutes, 'in_time' => ! $words || $e->took_minutes === null || $rtoHours === null ? null : $e->took_minutes <= $rtoHours * 60,
            'found' => $words ? $e->found : ($e->found === null ? null : '•••'), 'version' => $e->version_number];
    }

    public static function mayRecord(?User $u, Policy $p): bool
    {
        return $u !== null && $p->cat === Written::PLAN && $p->company_id !== null && self::companies($u, [(string) $p->company_id]) !== [] && hub_can($u, 'policies', 'e')
            && hub_scope(Policy::query(), 'policies', $u)->whereKey($p->getKey())->exists();
    }

    /** أوّلُ يومٍ يُقبل فيه تمرينٌ على هذه الخطّة: يومُ أوّلِ اعتمادٍ لها، و`null` لم تُعتمد لها نسخة */
    public static function recordFrom(Policy $p): ?string
    {
        $at = self::approved($p)->min('approved_at');

        return $at === null ? null : substr((string) $at, 0, 10);
    }

    /** نسخُها التي اعتُمدت ولو حلّ غيرُها محلَّها: التمرينُ على ما كان نافذاً في يومه @return \Illuminate\Database\Eloquent\Builder<WrittenVersion> */
    private static function approved(Policy $p)
    {
        return WrittenVersion::query()->where('module', Policy::MODULE)->where('record_id', $p->getKey())->whereIn('state', ['in_force', 'replaced']);
    }

    /**
     * نتيجةُ تمرين. ومهمّةُ ما كُشف تُفتح بطلب مسجِّلها، مرّةً واحدةً لكلِّ تمرين. والنتيجةُ نفسُها من صاحبها ليومها مرّتين
     * نقرةٌ مكرّرة: يعود التمرينُ المسجَّل.
     *
     * @param  array{day: string, kind: string, outcome: string, took_minutes?: int|string|null, found?: ?string, open_task?: mixed, assignee_id?: ?string, task_due?: ?string}  $in
     * @return array{exercise: ContinuityExercise, task: ?Task}
     */
    public static function record(User $u, Policy $p, array $in): array
    {
        abort_unless(self::mayRecord($u, $p), 403, 'تسجيلُ التمرين لمن يملك تعديلَ الخطّة');
        $day = CarbonImmutable::parse($in['day'])->toDateString();
        $took = filled($in['took_minutes'] ?? null) ? (int) $in['took_minutes'] : null;
        $found = filled($in['found'] ?? null) ? trim((string) $in['found']) : null;
        $wants = filter_var($in['open_task'] ?? false, FILTER_VALIDATE_BOOL);
        $refuse = fn (string $k, string $says) => throw ValidationException::withMessages([$k => $says]);
        if ($day > today()->toDateString()) $refuse('day', 'يُسجَّل التمرينُ بعد أن يقع.');
        if ($in['kind'] === 'tabletop' && $took !== null) $refuse('took_minutes', 'تمرينُ الطاولة لا يقيس زمنَ التعافي. اترك الزمنَ فارغاً.');
        if ($in['outcome'] !== 'passed' && $found === null) $refuse('found', 'اكتب ما الذي لم ينجح.');
        if ($wants && $found === null) $refuse('found', 'اكتب ما كُشف لتُفتح له مهمّة.');
        if ($wants && ! hub_can($u, 'tasks', 'a')) $refuse('open_task', 'فتحُ المهمّة يحتاج صلاحيةَ إنشاء المهامّ.');
        $v = self::approved($p)->whereDate('approved_at', '<=', $day)->orderByDesc('number')->orderBy('id')->first();
        if ($v === null) $refuse('day', 'لم تكن للخطّة نسخةٌ معتمدةٌ في ذلك اليوم.');

        return DB::transaction(function () use ($u, $p, $in, $day, $took, $found, $wants, $v) {
            DB::table('policies')->where('id', $p->getKey())->lockForUpdate()->value('id');
            $same = ContinuityExercise::where('policy_id', $p->getKey())->whereDate('day', $day)->where('kind', $in['kind'])->where('outcome', $in['outcome'])->where('recorded_by', $u->id)
                ->orderBy('created_at')->orderBy('id')->get()->first(fn (ContinuityExercise $x) => $x->took_minutes === $took && (string) $x->found === (string) $found);
            if ($same !== null) return ['exercise' => $same, 'task' => $wants ? (self::task((string) $same->id) ?? self::openTask($u, $p, $same, $in)) : null];

            $e = ContinuityExercise::create(['policy_id' => $p->getKey(), 'company_id' => $p->company_id, 'version_number' => $v->number, 'day' => $day, 'kind' => $in['kind'],
                'outcome' => $in['outcome'], 'took_minutes' => $took, 'found' => $found, 'recorded_by' => $u->id]);
            hub_audit(Written::AUDIT_ACTION, 'policies', (string) $p->getKey(), 'تمرين: ' . $p->title, ['after' => ['day' => $day, 'kind' => $e->kind, 'outcome' => $e->outcome, 'version' => $v->number]]);

            return ['exercise' => $e, 'task' => $wants ? self::openTask($u, $p, $e, $in) : null];
        });
    }

    /** @param array<string, mixed> $in */
    private static function openTask(User $u, Policy $p, ContinuityExercise $e, array $in): Task
    {
        $company = (string) RecordCompany::of('policies', $p);
        $to = filled($in['assignee_id'] ?? null) ? (string) $in['assignee_id'] : null;
        if ($to !== null && ! isset(\App\Support\Insights\Sales\SalesFollowUp::assignable($company)[$to])) throw ValidationException::withMessages(['assignee_id' => 'هذا الشخص لا يرى مهامَّ هذه الشركة']);

        return Remediation::open(['kind' => 'continuity', 'module' => 'policies', 'record' => (string) $p->getKey(), 'key' => 'continuity:exercise:' . $e->id, 'title' => 'ما كشفه تمرين ' . $p->title,
            'name' => (string) $p->title, 'body' => "كشف تمرينُ {$e->day->toDateString()}:\n" . $e->found, 'company_id' => $company, 'project_id' => null],
            ['assignee_id' => $to, 'due' => filled($in['task_due'] ?? null) ? $in['task_due'] : now()->addDays(14)->toDateString()], $u)['task'];
    }

    public static function task(string $exerciseId): ?Task
    {
        return Remediation::existing('continuity:exercise:' . $exerciseId);
    }
}
