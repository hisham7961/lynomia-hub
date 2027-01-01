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
use App\Support\Platform\Approvals\ApprovalWords;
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
        'forces' => ['rivalry' => 'المنافسة القائمة', 'buyers' => 'قوة العملاء', 'suppliers' => 'قوة المورّدين', 'entrants' => 'داخلون جدد', 'substitutes' => 'بدائل'],
        'pestle' => ['political' => 'سياسي', 'economic' => 'اقتصادي', 'social' => 'اجتماعي', 'technological' => 'تقني', 'legal' => 'قانوني', 'environmental' => 'بيئي'],
    ];

    /** اسمُ كلِّ تحليل. وليس للنقاط كلِّها عنوانٌ في الصفحة */
    public const KINDS = ['swot' => 'داخل الشركة وحولها', 'forces' => 'قوى السوق الخمس', 'pestle' => 'ما حولنا'];

    /** عملاتُ المبادرة وأسماؤها في سجل المشاريع */
    public const CURRENCIES = ['KWD' => 'د.ك', 'USD' => 'دولار', 'SAR' => 'ريال', 'AED' => 'درهم', 'EUR' => 'يورو'];

    /** الأجزاءُ وما يُقارن من كلٍّ منها بين نسختين */
    public const PARTS = ['points' => Point::class, 'goals' => Goal::class, 'measures' => Measure::class, 'initiatives' => Initiative::class];

    public static function start(User $u, string $companyId, string $name, string $from, string $to): Plan
    {
        abort_unless(PlanAccess::mayWrite($u, $companyId), 403, 'كتابةُ الخطة لمن يعدّل الأهداف في هذه الشركة');

        return DB::transaction(function () use ($u, $companyId, $name, $from, $to) {
            Company::whereKey($companyId)->lockForUpdate()->value('id');
            // ضغطتان على «ابدأ»: الخطةُ التي بدأت ولم يُكتب فيها شيءٌ هي نفسُها
            if ($same = self::untouched($companyId, $name, $from, $to)) return $same;
            $p = Plan::query()->create(['company_id' => $companyId, 'name' => $name, 'created_by' => $u->id]);
            PlanVersion::query()->create(['plan_id' => $p->id, 'starts_on' => $from, 'ends_on' => $to, 'owner_id' => $u->id, 'writers' => [(string) $u->id]]);
            self::log($p, 'بدء خطة');

            return $p;
        });
    }

    private static function untouched(string $companyId, string $name, string $from, string $to): ?Plan
    {
        $v = PlanVersion::query()->whereIn('plan_id', Plan::query()->where('company_id', $companyId)->where('name', $name)->where('state', 'draft')->select('id'))
            ->where('state', 'draft')->whereNull('aim')->whereDate('starts_on', $from)->whereDate('ends_on', $to);
        foreach (array_keys(self::PARTS) as $part) $v->whereDoesntHave($part);

        return Plan::query()->find($v->latest('created_at')->value('plan_id'));
    }

    /** آخرُ نسخةٍ لم تُلغَ */
    public static function latest(Plan $p): PlanVersion
    {
        $q = PlanVersion::query()->where('plan_id', $p->id);
        $q->orderByRaw("case when state = 'cancelled' then 1 else 0 end")->orderByDesc('version');

        return $q->firstOrFail();
    }

    /** نسخةٌ برقمها وأجزائها كلِّها، أيّاً كان حالُها */
    public static function version(Plan $p, int $number): ?PlanVersion
    {
        $v = $p->versions()->where('version', $number)->latest('version')->first();

        return $v?->setRelation('plan', $p)->load(array_keys(self::PARTS));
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
            $v = PlanVersion::query()->create(['plan_id' => $p->id, 'version' => 1 + (int) $p->versions()->max('version'), 'base_version' => $was->version, 'writers' => [(string) $u->id]]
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

    /** تُلغى المسودةُ التي بُدئت خطأً: خطةٌ لم تُعتمد تنتهي، ونسخةٌ جديدة تعود الخطةُ منها إلى النافذة */
    public static function cancel(User $u, Plan $p, string $why): void
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'إلغاءُ المسودة لمن يعدّل الأهداف في هذه الشركة');
        self::locked($p, function (Plan $p) use ($u, $why) {
            $v = self::latest($p);
            self::refuse($p->state === 'ended' || $v->state !== 'draft', 'لا مسودةَ لتُلغى.');
            abort_unless(PlanAccess::wrote($u, $v) || hub_flag($u, 'approve'), 403, 'يلغي المسودةَ من كتب فيها أو من يعتمدها');
            $keys = $v->initiatives()->pluck('key')->all();
            $v->update(['state' => 'cancelled', 'decided_by' => $u->id, 'decided_at' => now(), 'decided_note' => $why]);
            self::release($keys);
            if ($p->state === 'draft') $p->update(['state' => 'ended', 'ended_why' => $why]);
            self::log($p, "إلغاء مسودة النسخة {$v->version}", ['reason' => hub_fit($why, 300)]);
        });
    }

    /** مبادرةٌ جاءت من فرصةٍ ولم تبقَ في نسخةٍ قائمة: تعود الفرصةُ إلى صفّها @param list<string> $keys */
    private static function release(array $keys): void
    {
        $kept = Initiative::query()->whereIn('key', $keys)->whereHas('planVersion', fn ($q) => $q->where('state', '!=', 'cancelled'))->pluck('key')->all();
        OpportunityLink::query()->where('kind', 'initiative')->whereIn('target_id', array_diff($keys, $kept))->delete();
    }

    /** ما ينقص قبل الإرسال @return list<string> */
    public static function lacks(PlanVersion $v): array
    {
        [$goals, $points, $starts] = [$v->goals()->get(), $v->points()->get(), $v->initiatives()->get()];
        $ids = $goals->pluck('objective_id');
        $gone = $goals->count() - Objective::whereIn('id', $ids)->count();
        $measured = KeyResult::whereIn('objective_id', $ids)->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'ملغاة'))->distinct()->pluck('objective_id')->all();
        $bare = $gone > 0 ? 0 : $goals->whereNotIn('objective_id', $measured)->count();

        return array_values(array_filter([
            blank($v->aim) ? 'اكتب إلى أين نريد أن نصل.' : null,
            $v->owner_id === null ? 'حدد صاحبَ الخطة.' : null,
            $v->ends_on->lte(today()) ? 'مدةُ الخطة انتهت. غيّر موعدَها.' : null,
            $points->where('suggested', true)->isNotEmpty() ? 'في التحليل بنودٌ اقترحها الذكاء ولم تُحسم. اقبلها أو احذفها.' : null,
            $points->isEmpty() ? 'اكتب أين نحن الآن: بندٌ واحد على الأقل في التحليل.' : null,
            $goals->isEmpty() ? 'أضف هدفاً واحداً على الأقل.' : null,
            $gone > 0 ? 'في الخطة هدفٌ حُذف من سجل الأهداف. أخرجه منها.' : null,
            $bare > 0 ? "في الخطة {$bare} من الأهداف بلا نتيجةٍ رئيسية تقيسه." : null,
            $starts->contains(fn (Initiative $i) => $i->person_id === null || $i->due_on === null) ? 'لكلِّ مبادرة مسؤولٌ وموعد.' : null,
            $v->base_version !== null && blank($v->because) ? 'اكتب لماذا نغيّر الخطة.' : null,
            $v->base_version !== null && blank($v->trade_off) ? 'اكتب ما الذي نتركه أو نؤخّره لأجل هذا التغيير.' : null,
        ]));
    }

    /** يُحفظ مع النسخة كلُّ ما يدخل في الحكم عليها، ودليلُ تحليلها: ما يتغيّر بعدها في السجلات يُقال ولا يبدّلها */
    public static function submit(User $u, Plan $p): PlanVersion
    {
        return self::draft($u, $p, function (PlanVersion $v) use ($u, $p) {
            if ($lacks = self::lacks($v)) throw ValidationException::withMessages(['plan' => $lacks]);
            [$goals, $points] = [$v->goals()->get(), $v->points()->get()];
            $pins = GoalStanding::pins($goals->toBase());
            foreach ($goals as $g) $g->update(['pinned' => $pins[$g->objective_id]]);
            $pins = PointEvidence::pins($points->toBase());
            foreach ($points as $x) $x->update(['pinned' => $pins[$x->key]]);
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

    /** تعود مسودةً، وتُقرأ أهدافُها ودليلُها حيّةً حتى تُرسل ثانية @param array<string, mixed> $said */
    private static function reopen(PlanVersion $v, array $said): void
    {
        $v->update(['state' => 'draft'] + $said);
        foreach ([...$v->goals()->get(), ...$v->points()->get()] as $row) $row->update(['pinned' => null]);
    }

    /** @param ?string $seen بصمةُ ما عُرض على المعتمِد (`PlanPrint`). من الشاشة تأتي دائماً، وفارغةً إن حُذفت من النموذج */
    public static function decide(User $u, Plan $p, bool $yes, ?string $note, ?string $seen = null): PlanVersion
    {
        return self::locked($p, function (Plan $p) use ($u, $yes, $note, $seen) {
            $v = self::latest($p);
            self::refuse($v->state !== 'waiting' || $p->state === 'ended', 'لا نسخةَ تنتظر الاعتماد.');
            abort_unless(PlanAccess::mayDecide($u, $p, $v), 403, 'يعتمد الخطةَ من يحمل راية الاعتماد ولم يكتب فيها');
            $said = ['decided_by' => $u->id, 'decided_at' => now(), 'decided_note' => $note];
            if (! $yes) {
                self::reopen($v, $said);
                self::log($p, "إعادة النسخة {$v->version} للتعديل", ['reason' => hub_fit((string) $note, 300)]);

                return $v;
            }
            abort_if(($no = PlanAccess::whyNotApprove($u, $v)) !== null, 403, (string) $no);
            self::refuse($seen !== null && ! hash_equals(PlanPrint::of($v), $seen), 'تغيّرت النسخةُ بعد أن فتحتها. اقرأها كما هي الآن ثم اعتمدها.');
            // بقفلٍ في الخطوتين: القراءةُ المقفلة ترى ما ثُبِّت الآن، والاستعلامُ المتداخل بلا قفلٍ يقرأ لقطةً قد تسبقه
            $running = Plan::query()->where('company_id', $p->company_id)->where('state', 'in_force')->where('id', '!=', $p->id)->orderBy('id')->lockForUpdate()->pluck('id');
            $other = PlanVersion::query()->whereIn('plan_id', $running)->where('state', 'in_force')->whereDate('starts_on', '<=', $v->ends_on->toDateString())->whereDate('ends_on', '>=', $v->starts_on->toDateString())->lockForUpdate()->exists();
            self::refuse($other, 'للشركة خطةٌ نافذة في هذه المدة. أنهِها أو غيّر المدة.');
            self::inForce($p)?->update(['state' => 'replaced']);
            $v->update(['state' => 'in_force'] + $said);
            $p->update(['state' => 'in_force']);
            self::log($p, "اعتماد النسخة {$v->version}");
            if (PlanAccess::wrote($u, $v)) {
                hub_audit(TwoPeople::AUDIT_OWNER_SELF, 'okrs', null, "خطة «{$p->name}»، النسخة {$v->version}", ['company_id' => $p->company_id, 'reason' => 'كتب فيها واعتمدها، وهذا مسموحٌ للمالك وحدَه']);
            }

            return $v;
        }, company: true);
    }

    public static function end(User $u, Plan $p, string $why): void
    {
        self::locked($p, function (Plan $p) use ($u, $why) {
            $v = self::inForce($p);
            self::refuse($v === null || $p->state !== 'in_force', 'لا خطةَ نافذة لتُنهى.');
            abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id) && hub_flag($u, 'approve'), 403, 'إنهاءُ الخطة لمن يعتمدها');
            $p->update(['state' => 'ended', 'ended_why' => $why]);
            self::log($p, 'إنهاء الخطة', ['reason' => hub_fit($why, 300)]);
            DB::afterCommit(fn () => rescue(fn () => PlanWatch::check($p)));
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
            $row = $key !== null ? $v->$part()->where('key', $key)->firstOrFail() : new $class(['version_id' => $v->id, 'key' => self::keyOf($v, $part, $in), 'pos' => (int) $v->$part()->max('pos') + 1]);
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
            if ($part === 'initiatives') self::release([$key]);
            self::log($p, 'حذف ' . self::WORDS[$part]);
        });
    }

    /** هدفٌ أو مؤشرٌ حُذف من المسودة ثم أُعيد يعود بمفتاحه، فتبقى مراجعاتُه وما يخدمه متصلةً به @param array<string, mixed> $in */
    private static function keyOf(PlanVersion $v, string $part, array $in): string
    {
        $same = ['goals' => ['objective_id'], 'measures' => ['metric', 'span']][$part] ?? null;
        $was = $same === null || $v->base_version === null ? null : PlanVersion::query()->where('plan_id', $v->plan_id)->where('version', $v->base_version)->firstOrFail()
            ->$part()->where(array_intersect_key($in, array_flip($same)))->value('key');

        return $was !== null && ! $v->$part()->where('key', $was)->exists() ? $was : (string) Str::uuid();
    }

    private const WORDS = ['points' => 'بند تحليل', 'goals' => 'هدف', 'measures' => 'مؤشر', 'initiatives' => 'مبادرة'];

    /* ── مشروعُ المبادرة ── */

    public static function link(User $u, Plan $p, string $key, string $projectId): void
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'ربطُ المبادرة لمن يعدّل الأهداف في هذه الشركة');
        self::locked($p, function (Plan $p) use ($u, $key, $projectId) {
            self::refuse($p->state === 'ended', 'الخطةُ انتهت، وما فيها للقراءة.');
            $open = hub_read('projects', $u)?->where('company_id', $p->company_id)->where('id', $projectId)->exists();
            if (! $open) throw ValidationException::withMessages(['project_id' => 'اختر مشروعاً من مشاريع هذه الشركة.']);
            Initiative::query()->where('key', $key)->whereIn('version_id', array_filter([self::latest($p)->id, self::inForce($p)?->id]))->orderBy('id')->firstOrFail();
            $one = self::projectOf($p, $key);
            self::refuse($one !== null && $one->state === 'linked' && Project::whereKey($one->project_id)->exists(), 'للمبادرة مشروعٌ مرتبط.');
            $one ??= new InitiativeProject(['plan_id' => $p->id, 'initiative_key' => $key]);
            $one->fill(['project_id' => $projectId, 'state' => 'linked', 'asked_by' => $u->id, 'decided_by' => $u->id, 'decided_at' => now(), 'note' => null, 'idea_was' => self::idea($key, $projectId)])->save();
            self::log($p, 'ربط مبادرة بمشروع', ['after' => ['project_id' => $projectId]]);
        });
    }

    /** يفكّ ربطاً خاطئاً. المشروعُ يبقى كما هو، والفكرةُ تعود كما كانت إن كان الربطُ هو الذي كتب مشروعَها */
    public static function unlink(User $u, Plan $p, string $key, string $why): void
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'فكُّ الربط لمن يعدّل الأهداف في هذه الشركة');
        self::locked($p, function (Plan $p) use ($u, $key, $why) {
            self::refuse($p->state === 'ended', 'الخطةُ انتهت، وما فيها للقراءة.');
            $one = self::projectOf($p, $key);
            // من لا يقرأ المشروعَ لا يُقال له إن له مشروعاً يُفكّ
            self::refuse($one === null || $one->state !== 'linked' || ! hub_read('projects', $u)?->where('id', $one->project_id)->exists(), 'لا مشروعَ مرتبطاً بهذه المبادرة ممّا يظهر لحسابك.');
            $was = $one->project_id;
            if ($one->idea_was !== null) self::ideaOf($key)?->where('project_id', $was)->get()->each(fn (Idea $i) => $i->update(['project_id' => null, 'status' => $one->idea_was === '' ? null : $one->idea_was]));
            $one->update(['state' => 'unlinked', 'project_id' => null, 'decided_by' => $u->id, 'decided_at' => now(), 'note' => $why, 'idea_was' => null]);
            self::log($p, 'فك ربط مبادرة بمشروع', ['reason' => hub_fit($why, 300), 'before' => ['project_id' => $was]]);
        });
    }

    /** يطلب مشروعاً لها، ولا يُنشأ حتى يعتمده آخر */
    public static function ask(User $u, Plan $p, string $key): void
    {
        abort_unless(PlanAccess::mayWrite($u, (string) $p->company_id), 403, 'طلبُ المشروع لمن يعدّل الأهداف في هذه الشركة');
        self::locked($p, function (Plan $p) use ($u, $key) {
            self::refuse($p->state !== 'in_force' || self::inForce($p)?->initiatives()->where('key', $key)->exists() !== true, 'يُطلب المشروعُ لمبادرةٍ في خطةٍ نافذة.');
            $one = self::projectOf($p, $key);
            self::refuse($one !== null && ! in_array($one->state, ['refused', 'unlinked'], true), 'للمبادرة مشروعٌ أو طلبٌ قائم.');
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

    /** ما يمنع من يجيب من **إنشائه**: حسابُه وحسابُ من طلبه لشخصٍ واحد. وله أن يرفض */
    public static function whyNotCreate(User $u, InitiativeProject $one): ?string
    {
        return ($k = TwoPeople::oneOf($u, [(string) $one->asked_by])) === null ? null : ApprovalWords::of($k);
    }

    /** أيُنشئه لو أجاب بنعم؟ من لا ينشئه يُقال له ذلك قبل أن يُسأل عن هويّته */
    public static function mayAnswer(User $u, Plan $p, string $key): bool
    {
        return ($one = self::projectOf($p, $key)) !== null && self::mayCreateProject($u, $p, $one) && self::whyNotCreate($u, $one) === null;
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
            abort_if(($no = self::whyNotCreate($u, $one)) !== null, 403, (string) $no);
            // من النسخة النافذة وحدَها: ما كُتب في مسودةٍ بعدها لم يعتمده أحد
            $i = $p->state === 'in_force' ? self::inForce($p)?->initiatives()->where('key', $key)->orderBy('id')->first() : null;
            self::refuse(! $i instanceof Initiative, 'المبادرةُ ليست في خطةٍ نافذة، فلا يُنشأ لها مشروع.');
            // فرصةٌ سبق أن صارت مشروعاً: هو مشروعُ المبادرة، ولا يُنشأ ثانٍ
            $had = Idea::whereKey(OpportunityLink::query()->where('kind', 'initiative')->where('target_id', $key)->value('idea_id'))->lockForUpdate()->value('project_id');
            $project = Project::where('company_id', $p->company_id)->find($had) ?? Project::create([
                'name' => Str::limit($i->name, 120, ''), 'status' => 'تخطيط', 'company_id' => $p->company_id, 'manager_id' => $i->person_id, 'start_date' => $i->starts_on, 'launch_exp' => $i->due_on,
                'budget' => $i->budget, 'currency' => self::CURRENCIES[$i->currency] ?? null, 'description' => trim("من الخطة «{$p->name}».\n\n" . (string) $i->what),
            ]);
            $one->update(['state' => 'linked', 'project_id' => $project->id, 'idea_was' => self::idea($key, (string) $project->id)] + $said);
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

    /** الفرصةُ التي صارت مبادرةً تحمل المشروعَ نفسَه @return ?string حالُها قبل ذلك، وnull إن لم يُكتب فيها شيء */
    private static function idea(string $key, string $projectId): ?string
    {
        $i = self::ideaOf($key)?->whereNull('project_id')->lockForUpdate()->get()->get(0);
        if (! $i instanceof Idea) return null;
        $was = (string) $i->status;
        $i->update(['project_id' => $projectId, 'status' => 'قيد التنفيذ']);

        return $was;
    }

    /** @return ?\Illuminate\Database\Eloquent\Builder<Idea> */
    private static function ideaOf(string $key): ?\Illuminate\Database\Eloquent\Builder
    {
        $id = OpportunityLink::query()->where('kind', 'initiative')->where('target_id', $key)->value('idea_id');

        return $id === null ? null : Idea::whereKey($id);
    }

    /**
     * القفلُ قبل أيِّ قراءة: لقطةُ MySQL تُؤخذ عند أوّل قراءة، فما قُرئ قبله قديم. والترتيبُ واحدٌ في كلِّ كاتب: الشركةُ
     * (لمن يحكم على خططها معاً)، ثم الخطة، ثم الفكرة.
     */
    public static function locked(Plan $p, callable $do, bool $company = false): mixed
    {
        return DB::transaction(function () use ($p, $do, $company) {
            if ($company) Company::whereKey($p->company_id)->lockForUpdate()->value('id');

            return $do(Plan::query()->whereKey($p->id)->lockForUpdate()->firstOrFail());
        });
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
