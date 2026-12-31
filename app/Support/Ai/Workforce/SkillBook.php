<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRunStep;
use App\Models\AiSkillStop;
use App\Models\User;
use App\Support\Platform\Redactor;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * **سجلُّ المهارات (E-009).** المهارةُ اسمٌ لأداةٍ قائمةٍ في «اسأل Hub»، لا بابٌ إلى البيانات: تقرأ بحقِّ الشخص المسؤول، ولا يُفتح ما كُتب بها
 * إلا لمن يرى مصدرَه (`Drafts`). ومن يدير يوقفها لشركةٍ كلِّها، فلا يقرأ بها أحدٌ فيها ولا يُكمَل بما قُرئ بها.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Skills/SkillRegister.php (أُعيدت كتابتُه)
 */
final class SkillBook
{
    public const AUDIT_STOP = 'إيقاف مهارة للموظفين الرقميين';

    public const AUDIT_LIFT = 'إعادة مهارة للموظفين الرقميين';

    /** ما يُعدّ من استعمالها */
    public const DAYS = 30;

    public static function ready(): bool
    {
        return SchemaCache::hasTable('ai_skill_stops');
    }

    /** مفاتيحُ ما أُوقف في كلِّ شركة @param list<string> $companies @return array<string, list<string>> */
    public static function stoppedIn(array $companies): array
    {
        $out = array_fill_keys($companies, []);
        if ($companies === [] || ! self::ready()) return $out;
        foreach (self::open($companies) as $s) $out[$s->company_id][] = $s->skill_key;

        return $out;
    }

    /** @return list<string> */
    public static function stopped(string $companyId): array
    {
        return self::stoppedIn([$companyId])[$companyId];
    }

    /** @param list<string> $companies @return Collection<int, AiSkillStop> */
    private static function open(array $companies): Collection
    {
        return AiSkillStop::query()->tap(fn ($q) => $q->whereIn('company_id', $companies))->where('lifted_at', null)->oldest('stopped_at')->oldest('id')->get();
    }

    /** أله أن يوقف مهارةً في هذه الشركة ويعيدها؟ null = له */
    public static function mayNotDecide(User $u, string $companyId): ?string
    {
        return self::ready() && TwoPeople::isPerson($u) && ! hub_is_client($u) && Door::manages($u, $companyId) ? null : 'إيقاف المهارة لمن يدير مركز الذكاء في هذه الشركة';
    }

    /** @return array{ok:bool, why?:string} */
    public static function stop(User $u, string $companyId, string $key, string $why): array
    {
        if (($no = self::mayNotDecide($u, $companyId)) !== null) return ['ok' => false, 'why' => $no];
        if (! isset(Roles::skills()[$key])) return ['ok' => false, 'why' => 'مهارة غير معروفة'];
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب سبب الإيقاف'];
        if (in_array($key, self::stopped($companyId), true)) return ['ok' => true];

        return DB::transaction(function () use ($u, $companyId, $key, $why) {
            $s = AiSkillStop::create(['company_id' => $companyId, 'skill_key' => $key, 'why' => $why, 'stopped_by' => $u->id, 'stopped_at' => now()]);
            hub_audit(self::AUDIT_STOP, Staff::MODULE, $s->id, Roles::skill($key), ['reason' => $why, 'after' => ['skill' => $key, 'company_id' => $companyId]]);

            return ['ok' => true];
        });
    }

    /** @return array{ok:bool, why?:string} */
    public static function lift(User $u, string $companyId, string $key, string $why): array
    {
        if (($no = self::mayNotDecide($u, $companyId)) !== null) return ['ok' => false, 'why' => $no];
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب سبب إعادتها'];

        return DB::transaction(function () use ($u, $companyId, $key, $why) {
            $open = AiSkillStop::query()->where('company_id', $companyId)->where('skill_key', $key)->where('lifted_at', null)->oldest('id')->tap(fn ($q) => $q->lockForUpdate())->get();
            if ($open->isEmpty()) return ['ok' => false, 'why' => 'هذه المهارة ليست موقوفة'];
            foreach ($open as $s) $s->forceFill(['lifted_by' => $u->id, 'lifted_at' => now(), 'lifted_why' => $why])->save();
            hub_audit(self::AUDIT_LIFT, Staff::MODULE, $open->last()->id, Roles::skill($key), ['reason' => $why, 'after' => ['skill' => $key, 'company_id' => $companyId]]);

            return ['ok' => true];
        });
    }

    /**
     * السجلُّ في شركةٍ بعين القارئ: من يعمل بها ممّن يراهم، وكم قرأ بها، وأيراها هو.
     *
     * @param  Collection<int, AiDeployment>  $seen  `Staff::visible`
     * @return list<array{key:string, label:string, reads:list<string>, stopped:?array{why:string, by:?string, at:?string}, yours:bool, lacks:?string, used_by:list<array{id:string, name:string}>, used:int, empty:int, last:?string}>
     */
    public static function of(User $u, string $companyId, Collection $seen): array
    {
        $keys = array_keys(Roles::skills());
        $crew = $seen->filter(fn (AiDeployment $d) => (string) $d->company_id === $companyId && $d->state === 'active')->values();
        $stops = self::ready() ? self::open([$companyId])->keyBy('skill_key') : collect();
        $by = $stops->isEmpty() ? collect() : User::withTrashed()->tap(fn ($q) => $q->whereIn('id', $stops->pluck('stopped_by')->filter()->unique()->values()))->pluck('name', 'id');
        $mine = array_flip(Acting::lends($u, $companyId, $keys, []));
        $did = AiRunStep::query()->tap(fn ($q) => $q->join('ai_runs', 'ai_runs.id', '=', 'ai_run_steps.run_id')->whereIn('ai_runs.deployment_id', $crew->pluck('id')))
            ->where('ai_run_steps.kind', 'read')->where('ai_run_steps.state', 'done')->where('ai_run_steps.done_at', '>=', now()->subDays(self::DAYS))
            ->groupBy('ai_run_steps.skill')->selectRaw('ai_run_steps.skill as k, count(*) as n, sum(case when ai_run_steps.why is null then 0 else 1 end) as empty_n, max(ai_run_steps.done_at) as at')->toBase()->get()->keyBy('k');
        $out = [];
        foreach ($keys as $k) {
            $hidden = array_values(array_filter(Roles::modules([$k]), fn (string $m) => ! hub_can($u, $m, 'v')));
            $s = $stops->get($k);
            $out[] = ['key' => $k, 'label' => Roles::skill($k), 'reads' => self::labels(Roles::modules([$k])),
                'stopped' => $s === null ? null : ['why' => $s->why, 'by' => $by[(string) $s->stopped_by] ?? null, 'at' => $s->stopped_at?->toIso8601String()],
                'yours' => isset($mine[$k]), 'lacks' => isset($mine[$k]) ? null : ($hidden === [] ? 'مصدرها غير مفعّل لهذه الشركة' : 'لا ترى: ' . implode('، ', self::labels($hidden))),
                'used_by' => array_values($crew->filter(fn (AiDeployment $d) => in_array($k, (array) $d->version?->skills, true))->map(fn (AiDeployment $d) => ['id' => $d->id, 'name' => $d->name])->all()),
                'used' => (int) ($did[$k]->n ?? 0), 'empty' => (int) ($did[$k]->empty_n ?? 0), 'last' => isset($did[$k]) ? substr((string) $did[$k]->at, 0, 10) : null];
        }
        // الموقوفُ ثم ما يعمل به أحدٌ ثم الباقي بترتيبه
        usort($out, fn (array $a, array $b) => [$a['stopped'] === null, $a['used_by'] === []] <=> [$b['stopped'] === null, $b['used_by'] === []]);

        return $out;
    }

    /** ما لا أداةَ له بعد، وما ينقصه @return array<string, string> */
    public static function missing(): array
    {
        static $all = null;

        return $all ??= require resource_path('ai/workforce/skills_off.php');
    }

    /** @param list<string> $modules @return list<string> */
    private static function labels(array $modules): array
    {
        return array_map(fn (string $m) => (string) (hub_mod($m)['label'] ?? $m), $modules);
    }

    /** شركاتُ السجلّ: ما يرى فيها موظفاً رقميّاً أو يديرها @param Collection<int, AiDeployment> $seen @return array<string, string> */
    public static function companies(User $u, Collection $seen): array
    {
        return \App\Models\Company::query()->tap(fn ($q) => $q->whereIn('id', Board::companyIds($u, $seen)))->oldest('name_ar')->oldest('id')->get()
            ->mapWithKeys(fn ($c) => [(string) $c->id => (string) ($c->name_ar ?: $c->name_en)])->all();
    }
}
