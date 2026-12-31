<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\AlertRule;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Task;
use App\Models\User;
use App\Support\Platform\Counted;
use App\Support\Platform\FlowMonitor;
use App\Support\Platform\Redactor;
use App\Support\Platform\RecordCompany;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * **عملٌ يبدأ من حدث (E-012).** المسارُ (`FlowRunner`) هو من يسمع، وسجلُّه `flow_runs` هو ما سُمع: لا طابورَ ثانياً. وما تشابه في دقائق
 * عملٌ واحد، وما جاء وعملُه مفتوحٌ ينتظر حتى يُحسم ثم يُنظر فيه معاً. وما مضى عليه يومان ليس خبراً.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Rhythm/Triggers.php (أُعيدت كتابتُه)
 */
final class Heard
{
    /** إجراءُ المسار */
    public const ACTION = 'digital';

    public const SETTLE_MINUTES = 5;

    public const OLD_DAYS = 2;

    public const AUDIT = 'مسار أسند عملاً إلى موظف رقمي';

    public static function ready(): bool
    {
        return SchemaCache::hasColumn('ai_runs', 'flow_id') && FlowMonitor::ready();
    }

    /** من يُختار في باني المسارات: يعمل، ومستواه يبدأ عملاً بنفسه، ويراه الباني @return array<string, string> */
    public static function choices(User $u): array
    {
        if (! self::ready()) return [];

        return Staff::visible($u)->filter(fn (AiDeployment $d) => $d->state === 'active' && (int) $d->version?->level >= Acts::LEVELS[Acts::OWN_ROUND] && Door::manages($u, (string) $d->company_id))
            ->mapWithKeys(fn (AiDeployment $d) => [$d->id => $d->name . '، ' . Roles::title($d->role_key) . ' في ' . ($d->company?->name_ar ?: $d->company?->name_en)])->all();
    }

    /** لماذا لا يُحفظ هذا الإجراء؟ والعنوانُ بلا قالب: يقرأ المهمّةَ من لا يرى حقولَ السجلّ */
    public static function bad(User $u, string $deployment, string $text): ?string
    {
        if (! isset(self::choices($u)[$deployment])) return 'اختر موظفاً رقمياً يعمل ومستواه الثالث: ما يبدؤه حدث يبدؤه بنفسه';
        if (trim(Redactor::text($text)) === '') return 'اكتب المطلوب من الموظف الرقمي';

        return str_contains($text, '{') ? 'المطلوب من الموظف الرقمي يُكتب بلا قوالب: قيم السجل لا تُنسخ إلى المهمة' : null;
    }

    /** أعمالُ الموظفين الرقميين في المسار: ما يُعدَّل في خانته، وهو أوّلُ من يُختار @return array<string, mixed>|null */
    public static function slot(User $u, Flow $f): ?array
    {
        $may = self::choices($u);

        foreach ((array) $f->actions as $a) {
            if (is_array($a) && ($a['type'] ?? null) === self::ACTION && isset($may[(string) ($a['deployment'] ?? '')])) return $a;
        }

        return null;
    }

    /**
     * وما سواه محفوظٌ لا خانةَ له: يُعرض ولا يُحذف بحفظ غيره. ومن لا يُختار الآن معه سببُه (`why`)
     *
     * @return list<array{name:?string, text:string, why:?string, act:array<string, mixed>}>
     */
    public static function rest(User $u, Flow $f): array
    {
        $slot = self::slot($u, $f);
        $may = self::choices($u);
        $out = [];
        foreach ((array) $f->actions as $a) {
            if (! is_array($a) || ($a['type'] ?? null) !== self::ACTION) continue;
            if ($slot !== null && $a === $slot) { $slot = null; continue; }
            $id = (string) ($a['deployment'] ?? '');
            $d = Staff::find($u, $id);
            $out[] = ['name' => $d?->name, 'text' => (string) ($a['text'] ?? ''), 'act' => $a, 'why' => match (true) {
                isset($may[$id]) => null,
                $d === null => 'الموظف الرقمي لم يعد موجوداً فيما تراه',
                $d->state !== 'active' => 'الموظف الرقمي لا يعمل',
                (int) $d->version?->level < Acts::LEVELS[Acts::OWN_ROUND] => 'مستواه لا يبدأ عملاً بنفسه',
                default => 'لا تدير الموظفين الرقميين في شركته',
            }];
        }

        return $out;
    }

    /** يُنادى من المسار: السماعُ وحدَه، والعملُ في دورة العامل. وما لا يُسمع له يظهر تعثّراً في سجلّ المسار */
    public static function hear(string $deployment, ?string $author): void
    {
        $d = self::ready() ? AiDeployment::query()->find($deployment) : null;
        if ($d === null || $d->state !== 'active') throw new \RuntimeException('الموظف الرقمي في هذا المسار لم يعد يعمل');
        if (! self::maySend($author, $d)) throw new \RuntimeException('من وضع هذا الإجراء لم يعد يدير الموظفين الرقميين في شركته. يحفظ المسارَ من يديرهم');
    }

    /** من وضع هذا الإجراء: آخرُ من حفظ المسار، أو كاتبُه @param array<string, mixed> $action */
    public static function author(array $action, ?string $createdBy): ?string
    {
        return is_string($action['by'] ?? null) ? $action['by'] : $createdBy;
    }

    /** أما زال من وضعه يملك أن يبدأ عملاً لهذا الموظف؟ حقُّه الآن لا يومَ كتبه */
    private static function maySend(?string $author, AiDeployment $d): bool
    {
        $a = blank($author) ? null : User::query()->with('role')->find($author);

        return $a !== null && TwoPeople::isPerson($a) && ! hub_is_client($a) && Door::manages($a, (string) $d->company_id);
    }

    /** @return int كم عملاً بدأ */
    public static function goOver(): int
    {
        if (! self::ready()) return 0;
        $n = 0;
        foreach (Flow::query()->where('enabled', true)->where('actions', 'like', '%"' . self::ACTION . '"%')->oldest('created_at')->oldest('id')->get() as $f) {
            foreach ((array) $f->actions as $a) {
                if (($a['type'] ?? null) !== self::ACTION) continue;
                try {
                    $n += (int) self::settle($f, (string) ($a['deployment'] ?? ''), (string) ($a['text'] ?? ''), self::author($a, $f->created_by));
                } catch (\Throwable $e) {
                    report($e);   // مسارٌ متعثّرٌ لا يحبس غيرَه
                }
            }
        }

        return $n;
    }

    private static function settle(Flow $f, string $deployment, string $what, ?string $author): bool
    {
        // من مُنع الآن (إيقافٌ، سقفُ مستوى، مسؤولٌ لم يعد يصلح) لا يبدأ، ويبقى ما سُمع في سجلّه
        if (! self::hasNews($f, $deployment) || ! Judge::of($deployment, Acts::OWN_ROUND)->ok()) return false;

        return DB::transaction(function () use ($f, $deployment, $what, $author): bool {
            // عاملان معاً: الثاني يجد عملَ الأوّل مفتوحاً
            $d = AiDeployment::query()->whereKey($deployment)->tap(fn ($q) => $q->lockForUpdate())->first();
            if ($d === null || ! self::maySend($author, $d) || AiRun::query()->where('deployment_id', $d->id)->where('flow_id', $f->id)->tap(fn ($q) => $q->whereIn('state', AiRun::OPEN))->exists()) return false;
            $news = self::news($f, $d->id)->where('id', '>', (int) Cache::get($none = "workforce:none:{$f->id}:{$d->id}", 0))->oldest('id')->get(['id', 'record_id', 'steps', 'created_at']);
            $last = (int) $news->max('id');
            $news = $news->filter(fn (FlowRun $r) => self::reached($r, $d->id))->values();
            if ($f->module === 'tasks') $news = self::notOurs($news);
            if ($news->isEmpty() || $news->min('created_at')->gt(now()->subMinutes(self::SETTLE_MINUTES))) return false;

            $p = User::query()->with('role')->find($d->responsible_user_id);
            $seen = $p === null ? [] : self::his($p, $d, $f, $news->pluck('record_id')->unique()->values()->all());
            if ($seen === []) {
                Cache::put($none, $last, now()->addMinutes(10));   // سجلّاتُ غيرِه لا تُفحص كلَّ دقيقة، ومن نال الحقَّ بعدها يُسمع له بعد دقائق

                return false;
            }
            $def = hub_mod((string) $f->module);
            $t = new Task(['title' => mb_substr(trim(Redactor::text($what)), 0, 290), 'status' => 'جديدة', 'priority' => 'متوسطة', 'company_id' => $d->company_id,
                'description' => 'بدأها مسار «' . $f->name . '» لـ«' . $d->name . '» (موظف رقمي) بعد ' . Counted::of(count($seen), 'event') . ' في «' . ($def['label'] ?? $f->module) . '».',
                'meta' => ['origin' => ['kind' => 'flow', 'module' => $f->module, 'record' => $seen[0], 'at' => now()->toDateTimeString()]]]);
            $t->forceFill(['assignee_deployment_id' => $d->id])->save();
            AiRun::create(['task_id' => $t->id, 'deployment_id' => $d->id, 'version_id' => $d->version_id, 'company_id' => $d->company_id, 'number' => 1, 'came_from' => 'rule', 'state' => 'queued', 'flow_id' => $f->id, 'heard_until' => $last]);
            hub_audit(self::AUDIT, 'tasks', (string) $t->id, $t->title, ['after' => ['assignee_deployment_id' => $d->id, 'flow' => $f->id, 'events' => count($seen)]]);

            return true;
        });
    }

    private static function hasNews(Flow $f, string $deployment): bool
    {
        return $deployment !== '' && self::news($f, $deployment)->where('created_at', '<=', now()->subMinutes(self::SETTLE_MINUTES))->exists();
    }

    /**
     * ما سُمع ولم يُنظر فيه. والوقتُ مع الرقم: `flow_runs` لا يُحفظ في النسخة، فأرقامُه تبدأ من جديدٍ بعد استعادة
     *
     * @return \Illuminate\Database\Eloquent\Builder<FlowRun>
     */
    private static function news(Flow $f, string $deployment): \Illuminate\Database\Eloquent\Builder
    {
        $last = AiRun::query()->where('deployment_id', $deployment)->where('flow_id', $f->id)->latest('created_at')->latest('heard_until')->first(['heard_until', 'created_at']);
        $q = FlowRun::query();
        $q->where('flow_id', $f->id)->where('created_at', '>=', now()->subDays(self::OLD_DAYS));
        if ($last !== null) $q->where(fn ($w) => $w->where('id', '>', (int) $last->heard_until)->orWhere('created_at', '>', $last->created_at));

        return $q;
    }

    /** أسمع الموظفُ في هذا التشغيل؟ تشغيلٌ سبق إضافةَ الإجراء، أو تعثّر فيه، أو كان لغيره، ليس منه */
    private static function reached(FlowRun $r, string $deployment): bool
    {
        return collect((array) $r->steps)->contains(fn ($s) => is_array($s) && ($s['type'] ?? null) === self::ACTION && ($s['ok'] ?? false) === true && ($s['deployment'] ?? null) === $deployment);
    }

    /**
     * مهمّةٌ بدأها مسارٌ ليست خبراً لمسار: قبولُ ناتجها يُكملها، فيسمع نفسَه ولا ينتهي.
     *
     * @param  \Illuminate\Database\Eloquent\Collection<int, FlowRun>  $news
     * @return \Illuminate\Database\Eloquent\Collection<int, FlowRun>
     */
    private static function notOurs(\Illuminate\Database\Eloquent\Collection $news): \Illuminate\Database\Eloquent\Collection
    {
        $ours = AiRun::query()->tap(fn ($q) => $q->whereIn('task_id', $news->pluck('record_id')->unique()->values()))->where('came_from', 'rule')->pluck('task_id')->flip();

        return $news->reject(fn (FlowRun $r) => isset($ours[(string) $r->record_id]))->values();
    }

    /** أيقول بدءُ العمل للمسؤول قيمةَ حقلٍ حُجب عنه؟ شرطُ المسار، وحالتُه، وما تقارنه قواعدُ التنبيه */
    private static function tells(User $p, Flow $f, array $def): bool
    {
        $told = [(string) $f->cond_field, $f->event === 'status' ? (string) (hub_status_field((string) $f->module)['key'] ?? '') : ''];
        if ($f->event === 'alert') foreach (AlertRule::query()->where('mod', $f->module)->where('status', 'مفعّلة')->oldest('id')->get(['field', 'val']) as $r) array_push($told, (string) $r->field, (string) $r->val);
        foreach ((array) $def['fields'] as $x) {
            if ((in_array($x['key'], $told, true) || in_array($x['col'] ?? '', $told, true)) && hub_field_mode($p, (string) $f->module, $x['key']) === 'hide') return true;
        }

        return false;
    }

    /** ممّا سُمع: سجلّاتُ شركته التي يراها الشخصُ المسؤول الآن @param list<string> $ids @return list<string> */
    private static function his(User $p, AiDeployment $d, Flow $f, array $ids): array
    {
        $module = (string) $f->module;
        $def = hub_mod($module);
        if ($def === null || ! hub_can($p, $module, 'v') || self::tells($p, $f, $def)) return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $some) {
            foreach (hub_scope((new ('App\\Models\\' . $def['model']))->newQuery()->whereIn('id', $some), $module, $p)->orderBy('id')->get() as $r) if (RecordCompany::of($module, $r) === (string) $d->company_id) $out[] = (string) $r->id;
        }

        return $out;
    }
}
