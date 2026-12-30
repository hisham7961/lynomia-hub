<?php

namespace App\Support\Insights\Strategy;

use App\Models\Company;
use App\Models\Idea;
use App\Models\KeyResult;
use App\Models\Objective;
use App\Models\Project;
use App\Models\Strategy\Goal;
use App\Models\Strategy\Initiative;
use App\Models\Strategy\InitiativeProject;
use App\Models\Strategy\Measure;
use App\Models\Strategy\OpportunityLink;
use App\Models\Strategy\Plan;
use App\Models\Strategy\PlanPart;
use App\Models\Strategy\PlanVersion;
use App\Models\Strategy\Point;
use App\Models\User;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Planning/{PlanDesk,PlanWriting}.php
 *
 * الكتابةُ في الخطة: مسودةٌ تُكتب، ثم تُرسل، ثم يعتمدها غيرُ من كتبها. المعتمدةُ مغلقة، والتغييرُ نسخةٌ
 * بعدها تقول لماذا، وما الذي نتركه لأجلها. والسابقةُ تبقى مقروءة.
 */
final class PlanDesk
{
    /** فعلُ التدقيق الواحد لكلِّ ما يُكتب في الخطط، والتفصيلُ في اسم القيد */
    public const AUDIT_ACTION = 'خطة استراتيجية';

    public const PLACES = [
        'swot' => ['strength' => 'قوة', 'weakness' => 'ضعف', 'opportunity' => 'فرصة', 'threat' => 'تهديد'],
        'pestle' => ['political' => 'سياسي', 'economic' => 'اقتصادي', 'social' => 'اجتماعي', 'technological' => 'تقني', 'legal' => 'قانوني', 'environmental' => 'بيئي'],
    ];

    /** عملاتُ المبادرة وأسماؤها في سجل المشاريع */
    public const CURRENCIES = ['KWD' => 'د.ك', 'USD' => 'دولار', 'SAR' => 'ريال', 'AED' => 'درهم', 'EUR' => 'يورو'];

    /** الأجزاءُ وما يُقارن من كلٍّ منها بين نسختين */
    public const PARTS = ['points' => Point::class, 'goals' => Goal::class, 'measures' => Measure::class, 'initiatives' => Initiative::class];

    public static function start(User $u, string $companyId, string $name, string $from, string $to): Plan
    {
        abort_unless(PlanAccess::mayWrite($u, $companyId), 403, 'كتابةُ الخطة لمن يعدّل الأهداف في هذه الشركة');

        return DB::transaction(function () use ($u, $companyId, $name, $from, $to) {
            $p = Plan::query()->create(['company_id' => $companyId, 'name' => $name, 'created_by' => $u->id]);
            PlanVersion::query()->create(['plan_id' => $p->id, 'starts_on' => $from, 'ends_on' => $to, 'owner_id' => $u->id, 'writers' => [(string) $u->id]]);
            self::log($p, 'بدء خطة');

            return $p;
        });
    }

    public static function latest(Plan $p): PlanVersion
    {
        return PlanVersion::query()->where('plan_id', $p->id)->latest('version')->firstOrFail();
    }

    public static function inForce(Plan $p): ?PlanVersion
    {
        return $p->versions()->where('state', 'in_force')->latest('version')->first();
    }

    /** يُقفل الخطةَ ويكتب في مسودتها، ويُسجّل من كتب @param callable(PlanVersion): mixed $write */
    public static function draft(User $u, Plan $p, callable $write): mixed
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'كتابةُ الخطة لمن يعدّل الأهداف في هذه الشركة');

        return self::locked($p, function (Plan $p) use ($u, $write) {
            $v = self::latest($p);
            self::refuse($p->state === 'ended', 'الخطةُ انتهت. ابدأ خطةً جديدة.');
            self::refuse($v->state !== 'draft', 'هذه النسخةُ مغلقة. افتح نسخةً جديدة لتغيّر فيها.');
            $v->update(['writers' => array_values(array_unique([...(array) $v->writers, (string) $u->id]))]);

            return $write($v);
        });
    }

    /** نسخةٌ بعد النافذة، بأجزائها ومفاتيحها نفسِها */
    public static function next(User $u, Plan $p): PlanVersion
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'كتابةُ الخطة لمن يعدّل الأهداف في هذه الشركة');

        return self::locked($p, function (Plan $p) use ($u) {
            $was = self::latest($p);
            self::refuse($p->state === 'ended', 'الخطةُ انتهت. ابدأ خطةً جديدة.');
            self::refuse($was->state !== 'in_force', 'هناك نسخةٌ لم تُحسم بعد.');
            $v = PlanVersion::query()->create(['plan_id' => $p->id, 'version' => $was->version + 1, 'base_version' => $was->version, 'writers' => [(string) $u->id]]
                + $was->only(['starts_on', 'ends_on', 'owner_id', 'aim']));
            foreach (self::PARTS as $part => $class) {
                foreach ($was->$part()->get() as $row) {
                    $copy = $row->replicate(['pinned']);
                    $copy->version_id = $v->id;
                    $copy->save();
                }
            }
            self::log($p, "فتح النسخة {$v->version}");

            return $v;
        });
    }

    /** ما ينقص قبل الإرسال @return list<string> */
    public static function lacks(PlanVersion $v): array
    {
        $goals = $v->goals()->get();
        $bare = $goals->reject(fn (Goal $g) => KeyResult::where('objective_id', $g->objective_id)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'ملغاة'))->exists())->count();
        $points = $v->points()->get();
        $starts = $v->initiatives()->get();

        return array_values(array_filter([
            blank($v->aim) ? 'اكتب إلى أين نريد أن نصل.' : null,
            $v->owner_id === null ? 'حدد صاحبَ الخطة.' : null,
            $v->ends_on->lte(today()) ? 'مدةُ الخطة انتهت. غيّر موعدَها.' : null,
            $points->where('suggested', true)->isNotEmpty() ? 'في التحليل بنودٌ اقترحها الذكاء ولم تُحسم. اقبلها أو احذفها.' : null,
            $points->isEmpty() ? 'اكتب أين نحن الآن: بندٌ واحد على الأقل في التحليل.' : null,
            $goals->isEmpty() ? 'أضف هدفاً واحداً على الأقل.' : null,
            $bare > 0 ? "في الخطة {$bare} من الأهداف بلا نتيجةٍ رئيسية تقيسه." : null,
            $starts->contains(fn (Initiative $i) => $i->person_id === null || $i->due_on === null) ? 'لكلِّ مبادرة مسؤولٌ وموعد.' : null,
            $v->base_version !== null && blank($v->because) ? 'اكتب لماذا نغيّر الخطة.' : null,
            $v->base_version !== null && blank($v->trade_off) ? 'اكتب ما الذي نتركه أو نؤخّره لأجل هذا التغيير.' : null,
        ]));
    }

    /** يُحفظ مع الأهداف ما كانت عليه، فلا يُخفَّض هدفٌ بعدها بلا أن يُرى */
    public static function submit(User $u, Plan $p): PlanVersion
    {
        return self::draft($u, $p, function (PlanVersion $v) use ($u, $p) {
            if ($lacks = self::lacks($v)) throw ValidationException::withMessages(['plan' => $lacks]);
            foreach ($v->goals()->get() as $g) $g->update(['pinned' => self::pin($g)]);
            $v->update(['state' => 'waiting', 'submitted_by' => $u->id, 'submitted_at' => now()]);
            self::log($p, "إرسال النسخة {$v->version} للاعتماد");

            return $v;
        });
    }

    /** من كتبها يستردّها قبل أن تُحسم */
    public static function withdraw(User $u, Plan $p): void
    {
        self::locked($p, function (Plan $p) use ($u) {
            $v = self::latest($p);
            self::refuse($v->state !== 'waiting', 'لا نسخةَ تنتظر الاعتماد.');
            abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id) && PlanAccess::wrote($u, $v), 403, 'يستردّ النسخةَ من كتب فيها');
            self::reopen($v, []);
            self::log($p, "استرداد النسخة {$v->version}");
        });
    }

    /** تعود مسودةً، وتُقرأ أهدافُها حيّةً حتى تُرسل ثانية @param array<string, mixed> $said */
    private static function reopen(PlanVersion $v, array $said): void
    {
        $v->update(['state' => 'draft'] + $said);
        foreach ($v->goals()->get() as $g) $g->update(['pinned' => null]);
    }

    public static function decide(User $u, Plan $p, bool $yes, ?string $note): PlanVersion
    {
        return self::locked($p, function (Plan $p) use ($u, $yes, $note) {
            $v = self::latest($p);
            self::refuse($v->state !== 'waiting' || $p->state === 'ended', 'لا نسخةَ تنتظر الاعتماد.');
            abort_unless(PlanAccess::mayDecide($u, $p, $v), 403, 'يعتمد الخطةَ من يحمل راية الاعتماد ولم يكتب فيها');
            $said = ['decided_by' => $u->id, 'decided_at' => now(), 'decided_note' => $note];
            if (! $yes) {
                self::reopen($v, $said);
                self::log($p, "إعادة النسخة {$v->version} للتعديل", ['reason' => hub_fit((string) $note, 300)]);

                return $v;
            }
            Company::whereKey($p->company_id)->lockForUpdate()->first(['id']);
            $other = PlanVersion::query()->where('state', 'in_force')->where('plan_id', '!=', $p->id)->whereDate('starts_on', '<=', $v->ends_on->toDateString())->whereDate('ends_on', '>=', $v->starts_on->toDateString())
                ->whereIn('plan_id', Plan::query()->where('company_id', $p->company_id)->where('state', 'in_force')->select('id'))->lockForUpdate()->exists();
            self::refuse($other, 'للشركة خطةٌ نافذة في هذه المدة. أنهِها أو غيّر المدة.');
            self::inForce($p)?->update(['state' => 'replaced']);
            $v->update(['state' => 'in_force'] + $said);
            $p->update(['state' => 'in_force']);
            self::log($p, "اعتماد النسخة {$v->version}");
            if (PlanAccess::wrote($u, $v)) {
                hub_audit(TwoPeople::AUDIT_OWNER_SELF, 'okrs', null, "خطة «{$p->name}»، النسخة {$v->version}", ['reason' => 'كتب فيها واعتمدها، وهذا مسموحٌ للمالك وحدَه']);
            }

            return $v;
        });
    }

    public static function end(User $u, Plan $p, string $why): void
    {
        self::locked($p, function (Plan $p) use ($u, $why) {
            $v = self::inForce($p);
            self::refuse($v === null || $p->state !== 'in_force', 'لا خطةَ نافذة لتُنهى.');
            abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id) && hub_flag($u, 'approve'), 403, 'إنهاءُ الخطة لمن يعتمدها');
            $p->update(['state' => 'ended', 'ended_why' => $why]);
            self::log($p, 'إنهاء الخطة', ['reason' => hub_fit($why, 300)]);
        });
    }

    /**
     * @param  'points'|'goals'|'measures'|'initiatives'  $part
     * @param  array<string, mixed>  $in  بعد التحقق
     */
    public static function save(User $u, Plan $p, string $part, ?string $key, array $in): PlanPart
    {
        return self::draft($u, $p, function (PlanVersion $v) use ($u, $p, $part, $key, $in) {
            $class = self::PARTS[$part];
            /** @var PlanPart $row */
            $row = $key !== null ? $v->$part()->where('key', $key)->firstOrFail() : new $class(['version_id' => $v->id, 'key' => (string) Str::uuid(), 'pos' => (int) $v->$part()->max('pos') + 1]);
            if ($part === 'goals' && $key === null) {
                $open = hub_read('okrs', $u)?->where('company_id', $p->company_id)->where('id', $in['objective_id'])->exists();
                if (! $open) throw ValidationException::withMessages(['objective_id' => 'اختر هدفاً من أهداف هذه الشركة.']);
                if ($v->goals()->where('objective_id', $in['objective_id'])->exists()) throw ValidationException::withMessages(['objective_id' => 'هذا الهدفُ في الخطة.']);
            }
            if ($part === 'measures') {
                if (! PlanView::area($u, PlanStanding::METRICS[$in['metric']][1], (string) $p->company_id)) throw ValidationException::withMessages(['metric' => 'لا تقرأ مصدرَ هذا المؤشر لهذه الشركة.']);
                if ($v->measures()->where('metric', $in['metric'])->where('span', $in['span'])->where('key', '!=', $row->key)->exists()) throw ValidationException::withMessages(['metric' => 'هذا المؤشرُ في الخطة بالمدة نفسها.']);
            }
            if ($part === 'initiatives' && isset($in['goals'])) $in['goals'] = array_values(array_intersect($v->goals()->pluck('key')->all(), (array) $in['goals']));
            $row->fill($in)->save();
            self::log($p, ($key !== null ? 'تعديل ' : 'إضافة ') . self::WORDS[$part]);

            return $row;
        });
    }

    public static function drop(User $u, Plan $p, string $part, string $key): void
    {
        self::draft($u, $p, function (PlanVersion $v) use ($p, $part, $key) {
            $row = $v->$part()->where('key', $key)->firstOrFail();
            $row->delete();
            // مبادرةٌ جاءت من فرصةٍ ثم حُذفت قبل أن تُعتمد: تعود الفرصةُ إلى صفّها
            if ($part === 'initiatives' && ! Initiative::query()->where('key', $key)->exists()) OpportunityLink::query()->where('kind', 'initiative')->where('target_id', $key)->delete();
            self::log($p, 'حذف ' . self::WORDS[$part]);
        });
    }

    private const WORDS = ['points' => 'بند تحليل', 'goals' => 'هدف', 'measures' => 'مؤشر', 'initiatives' => 'مبادرة'];

    /* ── مشروعُ المبادرة ── */

    public static function link(User $u, Plan $p, string $key, string $projectId): void
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'ربطُ المبادرة لمن يعدّل الأهداف في هذه الشركة');
        $open = hub_read('projects', $u)?->where('company_id', $p->company_id)->where('id', $projectId)->exists();
        if (! $open) throw ValidationException::withMessages(['project_id' => 'اختر مشروعاً من مشاريع هذه الشركة.']);
        self::locked($p, function (Plan $p) use ($u, $key, $projectId) {
            self::initiative($p, $key);
            $one = self::projectOf($p, $key);
            self::refuse($one !== null && $one->state === 'linked' && Project::whereKey($one->project_id)->exists(), 'للمبادرة مشروعٌ مرتبط.');
            ($one ?? new InitiativeProject(['plan_id' => $p->id, 'initiative_key' => $key]))
                ->fill(['project_id' => $projectId, 'state' => 'linked', 'asked_by' => $u->id, 'decided_by' => $u->id, 'decided_at' => now(), 'note' => null])->save();
            self::idea($key, $projectId);
            self::log($p, 'ربط مبادرة بمشروع');
        });
    }

    /** يطلب مشروعاً لها، ولا يُنشأ حتى يعتمده آخر */
    public static function ask(User $u, Plan $p, string $key): void
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'طلبُ المشروع لمن يعدّل الأهداف في هذه الشركة');
        self::locked($p, function (Plan $p) use ($u, $key) {
            self::refuse(self::inForce($p) === null || ! self::inForce($p)->initiatives()->where('key', $key)->exists(), 'يُطلب المشروعُ لمبادرةٍ في خطةٍ معتمدة.');
            $one = self::projectOf($p, $key);
            self::refuse($one !== null && $one->state !== 'refused', 'للمبادرة مشروعٌ أو طلبٌ قائم.');
            ($one ?? new InitiativeProject(['plan_id' => $p->id, 'initiative_key' => $key]))->fill(['state' => 'asked', 'asked_by' => $u->id, 'decided_by' => null, 'decided_at' => null, 'note' => null])->save();
            self::log($p, 'طلب مشروع لمبادرة');
        });
    }

    /** يعتمد المشروعَ من يملك إضافةَ المشاريع وراية الاعتماد، ولم يطلبه (والمالكُ مستثنى باستثناءٍ مسجَّل) */
    public static function mayCreateProject(User $u, Plan $p, InitiativeProject $one): bool
    {
        return TwoPeople::isPerson($u) && PlanAccess::mayRead($u, (string) $p->company_id) && hub_can($u, 'projects', 'a') && ! hub_needs_approval($u, 'projects', 'a')
            && hub_flag($u, 'approve') && (hub_is_owner($u) || (string) $one->asked_by !== (string) $u->id);
    }

    public static function answer(User $u, Plan $p, string $key, bool $yes, ?string $note = null): ?Project
    {
        return self::locked($p, function (Plan $p) use ($u, $key, $yes, $note) {
            $one = self::projectOf($p, $key);
            self::refuse($one === null || $one->state !== 'asked', 'لا طلبَ مشروعٍ مفتوحاً لهذه المبادرة.');
            abort_unless(self::mayCreateProject($u, $p, $one), 403, 'ينشئ المشروعَ من يملك إضافةَ المشاريع واعتمادَها، ولم يطلبه بنفسه');
            $said = ['decided_by' => $u->id, 'decided_at' => now(), 'note' => $note];
            if (! $yes) {
                $one->update(['state' => 'refused'] + $said);
                self::log($p, 'رفض مشروع لمبادرة', ['reason' => hub_fit((string) $note, 300)]);

                return null;
            }
            $i = self::initiative($p, $key);
            // فرصةٌ سبق أن صارت مشروعاً: هو مشروعُ المبادرة، ولا يُنشأ ثانٍ
            $had = Idea::whereKey(OpportunityLink::query()->where('kind', 'initiative')->where('target_id', $key)->value('idea_id'))->lockForUpdate()->value('project_id');
            $project = Project::where('company_id', $p->company_id)->find($had) ?? Project::create([
                'name' => Str::limit($i->name, 120, ''), 'status' => 'تخطيط', 'company_id' => $p->company_id, 'manager_id' => $i->person_id, 'start_date' => $i->starts_on, 'launch_exp' => $i->due_on,
                'budget' => $i->budget, 'currency' => self::CURRENCIES[$i->currency] ?? null, 'description' => trim("من الخطة «{$p->name}».\n\n" . (string) $i->what),
            ]);
            $one->update(['state' => 'linked', 'project_id' => $project->id] + $said);
            self::idea($key, (string) $project->id);
            self::log($p, 'إنشاء مشروع لمبادرة');
            if ((string) $one->asked_by === (string) $u->id) {
                hub_audit(TwoPeople::AUDIT_OWNER_SELF, 'projects', (string) $project->id, $project->name, ['reason' => 'طلب المشروعَ واعتمده، وهذا مسموحٌ للمالك وحدَه']);
            }

            return $project;
        });
    }

    public static function projectOf(Plan $p, string $key): ?InitiativeProject
    {
        return InitiativeProject::query()->where('plan_id', $p->id)->where('initiative_key', $key)->latest()->first();
    }

    private static function initiative(Plan $p, string $key): Initiative
    {
        return PlanVersion::query()->where('plan_id', $p->id)->whereHas('initiatives', fn ($q) => $q->where('key', $key))->latest('version')->firstOrFail()
            ->initiatives()->where('key', $key)->firstOrFail();
    }

    /** الفرصةُ التي صارت مبادرةً تحمل المشروعَ نفسَه */
    private static function idea(string $key, string $projectId): void
    {
        $id = OpportunityLink::query()->where('kind', 'initiative')->where('target_id', $key)->value('idea_id');
        if ($id !== null) Idea::whereNull('project_id')->find($id)?->update(['project_id' => $projectId, 'status' => 'قيد التنفيذ']);
    }

    /** @return array<string, mixed> */
    public static function pin(Goal $g): array
    {
        $o = Objective::withTrashed()->findOrFail($g->objective_id);

        return ['title' => $o->title, 'due' => $o->due?->toDateString(), 'krs' => KeyResult::where('objective_id', $o->id)->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'ملغاة'))
            ->orderBy('created_at')->orderBy('id')->get()->map(fn (KeyResult $k) => ['id' => (string) $k->id, 'title' => $k->title, 'start' => PlanStanding::plain($k->start_value),
                'target' => PlanStanding::plain($k->target_value), 'weight' => $k->weight === null ? '1' : PlanStanding::plain($k->weight), 'unit' => $k->unit])->all()];
    }

    public static function locked(Plan $p, callable $do): mixed
    {
        return DB::transaction(fn () => $do(Plan::query()->whereKey($p->id)->lockForUpdate()->firstOrFail()));
    }

    private static function refuse(bool $when, string $why): void
    {
        if ($when) throw ValidationException::withMessages(['plan' => $why]);
    }

    /** القيدُ في وحدة الأهداف، فلا يقرؤه من لا يقرؤها. واسمُ الخطة فيه، ولا اسمَ سجلٍّ آخر @param array<string, mixed> $extra */
    public static function log(Plan $p, string $what, array $extra = []): void
    {
        hub_audit(self::AUDIT_ACTION, 'okrs', null, "{$what}: {$p->name}", ['company_id' => $p->company_id] + $extra);
    }
}
