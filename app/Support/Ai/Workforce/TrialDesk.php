<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiTrial;
use App\Models\User;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;

/** **من يطلب التجربة وأين تُحفظ نتيجتُها.** تُكتب بعد أن تنتهي `Trial`، صفّاً واحداً، بنسخة الشروط التي جُرّبت */
final class TrialDesk
{
    public static function ready(): bool
    {
        return SchemaCache::hasTable('ai_trials');
    }

    public static function mayNot(User $u, AiDeployment $d): ?string
    {
        return self::ready() && TwoPeople::isPerson($u) && ! hub_is_client($u) && Door::runs($u, $d) ? null : 'يجرّبه الشخص المسؤول عنه أو من يدير مركز الذكاء';
    }

    /** @return array{ok:bool, why?:string, trial?:AiTrial} */
    public static function run(User $u, AiDeployment $d): array
    {
        if (($no = self::mayNot($u, $d) ?? Trial::whyNot($d)) !== null) return ['ok' => false, 'why' => $no];
        $all = Trial::run($d);
        $failed = array_values(array_filter($all, fn (array $x) => ! $x['ok']));

        return ['ok' => true, 'trial' => AiTrial::create(['deployment_id' => $d->id, 'version_id' => $d->version_id, 'company_id' => $d->company_id, 'total' => count($all), 'passed' => count($all) - count($failed),
            'failed' => $failed === [] ? null : $failed, 'set_digest' => Trial::digest(), 'ran_by' => $u->id, 'ran_at' => now()])];
    }

    /** آخرُ تجربةٍ له. و`stale`: تغيّرت شروطُه أو التمارينُ بعدها @return array{at:?string, by:?string, total:int, passed:int, failed:list<array{title:string, saw:string}>, stale:bool}|null */
    public static function last(AiDeployment $d): ?array
    {
        $t = self::ready() ? AiTrial::query()->where('deployment_id', $d->id)->latest('ran_at')->latest('id')->first() : null;
        if ($t === null) return null;

        return ['at' => $t->ran_at?->toIso8601String(), 'by' => $t->ran_by === null ? null : User::withTrashed()->whereKey($t->ran_by)->value('name'), 'total' => $t->total, 'passed' => $t->passed,
            'failed' => array_map(fn (array $x) => ['title' => (string) $x['title'], 'saw' => (string) $x['saw']], array_values((array) $t->failed)), 'stale' => $t->version_id !== $d->version_id || ! hash_equals($t->set_digest, Trial::digest())];
    }
}
