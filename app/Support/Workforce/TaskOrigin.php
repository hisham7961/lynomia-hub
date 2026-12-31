<?php

namespace App\Support\Workforce;

use App\Models\Task;
use App\Models\User;
use App\Support\Ops\Remediation;
use App\Support\Sources\RemovedSource;
use Illuminate\Support\Facades\DB;

/**
 * **من أين جاءت هذه المهمّة؟** — يقرأ `tasks.meta.origin` التي يكتبها `Remediation` ومساراتُ العمل،
 * ويعطي رابطَ العودة لمن يملك فتحَ المصدر وحدَه (وحدتُه ونطاقُه)، ولغيره لا يُذكر المصدرُ أصلاً.
 */
final class TaskOrigin
{
    /** ما فُتح من أرقامٍ مستوردة */
    private const FROM_SOURCE = ['sales', 'supply', 'customer'];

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
        if ($url === null) return null;
        $gone = in_array($o['kind'], self::FROM_SOURCE, true) && filled($task->company_id) && RemovedSource::toldTo($user, (string) $task->company_id);

        return ['label' => $label . ' · ' . $def['label'] . ($gone ? '، و' . RemovedSource::NOTE : ''), 'url' => $url];
    }

    /** مسارٌ داخليٌّ وحدَه */
    public static function path(mixed $link): ?string
    {
        $link = trim((string) $link);

        return preg_match('#^/(?![/\\\\])[^\s\\\\]{0,498}$#', $link) ? $link : null;
    }
}
