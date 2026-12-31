<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Task;
use App\Models\User;
use App\Support\Platform\Counted;
use App\Support\Platform\FlowMonitor;
use App\Support\Platform\Redactor;
use App\Support\Platform\RecordCompany;
use App\Support\Platform\SchemaCache;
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

    /** يُنادى من المسار: السماعُ وحدَه، والعملُ في دورة العامل. وما لا يُسمع له يظهر تعثّراً في سجلّ المسار */
    public static function hear(string $deployment): void
    {
        $d = self::ready() ? AiDeployment::query()->find($deployment) : null;
        if ($d === null || $d->state !== 'active') throw new \RuntimeException('الموظف الرقمي في هذا المسار لم يعد يعمل');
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
                    $n += (int) self::settle($f, (string) ($a['deployment'] ?? ''), (string) ($a['text'] ?? ''));
                } catch (\Throwable $e) {
                    report($e);   // مسارٌ متعثّرٌ لا يحبس غيرَه
                }
            }
        }

        return $n;
    }

    private static function settle(Flow $f, string $deployment, string $what): bool
    {
        // من مُنع الآن (إيقافٌ، سقفُ مستوى، مسؤولٌ لم يعد يصلح) لا يبدأ، ويبقى ما سُمع في سجلّه
        if (! self::hasNews($f, $deployment) || ! Judge::of($deployment, Acts::OWN_ROUND)->ok()) return false;

        return DB::transaction(function () use ($f, $deployment, $what): bool {
            // عاملان معاً: الثاني يجد عملَ الأوّل مفتوحاً
            $d = AiDeployment::query()->whereKey($deployment)->tap(fn ($q) => $q->lockForUpdate())->first();
            if ($d === null || AiRun::query()->where('deployment_id', $d->id)->where('flow_id', $f->id)->tap(fn ($q) => $q->whereIn('state', AiRun::OPEN))->exists()) return false;
            $news = self::news($f, $d->id)->where('id', '>', (int) Cache::get($none = "workforce:none:{$f->id}:{$d->id}", 0))->oldest('id')->get(['id', 'record_id', 'steps', 'created_at']);
            $last = (int) $news->max('id');
            $news = $news->filter(self::reached(...))->values();
            if ($news->isEmpty() || $news->min('created_at')->gt(now()->subMinutes(self::SETTLE_MINUTES))) return false;

            $p = User::query()->with('role')->find($d->responsible_user_id);
            $seen = $p === null ? [] : self::his($p, $d, (string) $f->module, $news->pluck('record_id')->unique()->values()->all());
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

    /** أسمع الموظفُ في هذا التشغيل؟ تشغيلٌ سبق إضافةَ الإجراء، أو تعثّر فيه، ليس منه */
    private static function reached(FlowRun $r): bool
    {
        return collect((array) $r->steps)->contains(fn ($s) => is_array($s) && ($s['type'] ?? null) === self::ACTION && ($s['ok'] ?? false) === true);
    }

    /** ممّا سُمع: سجلّاتُ شركته التي يراها الشخصُ المسؤول الآن @param list<string> $ids @return list<string> */
    private static function his(User $p, AiDeployment $d, string $module, array $ids): array
    {
        $def = hub_mod($module);
        if ($def === null || ! hub_can($p, $module, 'v')) return [];
        $out = [];
        foreach (array_chunk($ids, 500) as $some) {
            foreach (hub_scope((new ('App\\Models\\' . $def['model']))->newQuery()->whereIn('id', $some), $module, $p)->orderBy('id')->get() as $r) if (RecordCompany::of($module, $r) === (string) $d->company_id) $out[] = (string) $r->id;
        }

        return $out;
    }
}
