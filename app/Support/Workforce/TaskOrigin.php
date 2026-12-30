<?php

namespace App\Support\Workforce;

use App\Models\Task;
use App\Models\User;
use App\Support\Ops\Remediation;
use Illuminate\Support\Facades\DB;

/**
 * **من أين جاءت هذه المهمّة؟** — يقرأ `tasks.meta.origin` التي يكتبها `Remediation` ومساراتُ العمل،
 * ويعطي رابطَ العودة لمن يملك فتحَ المصدر وحدَه (وحدتُه ونطاقُه)، ولغيره لا يُذكر المصدرُ أصلاً.
 */
final class TaskOrigin
{
    /** @return array{label:string, url:string}|null */
    public static function of(Task $task, ?User $user = null): ?array
    {
        $user = $user ?? auth()->user();
        $o = (array) (((array) $task->meta)['origin'] ?? []);
        $module = (string) ($o['module'] ?? '');
        $record = (string) ($o['record'] ?? '');
        $label = $o['kind'] ?? '' ? (Remediation::KINDS[$o['kind']] ?? ($o['kind'] === 'flow' ? 'مسار عمل' : null)) : null;
        if (! $user || $label === null || $module === '' || ! ($def = hub_mod($module)) || ! hub_can($user, $module, 'v')) return null;
        $seen = $record !== '' && hub_scope(DB::table($def['table'])->where('id', $record), $module, $user)->exists();
        if ($record !== '' && ! $seen) return null;

        $url = self::path($o['link'] ?? null) ?? ($seen ? route('m.show', [$module, $record], false) : null);

        return $url === null ? null : ['label' => $label . ' · ' . $def['label'], 'url' => $url];
    }

    /** مسارٌ داخليٌّ وحدَه */
    public static function path(mixed $link): ?string
    {
        $link = trim((string) $link);

        return preg_match('#^/(?![/\\\\])[^\s\\\\]{0,498}$#', $link) ? $link : null;
    }
}
