<?php

namespace App\Support\Ai\Proposals;

/**
 * **أيخصّ الدليلُ السجلَّ الذي يُقترح تغييرُه؟** (C-041) — الاقتباسُ الصحيحُ من سجلٍّ لا صلةَ له لا يشهد لشيء.
 *
 * شركتان معروفتان مختلفتان: يُرفض دائماً. ثم تلزم صلة: السجلُّ نفسُه، أو أحدُهما يشير إلى الآخر، أو مشروعٌ واحد، أو شركةٌ واحدة.
 */
final class EvidenceLink
{
    /**
     * @param  list<array{module: string, record_id: string, quote: string}>  $evidence
     * @param  \Closure(string, string): ?object  $read  الصفُّ الخام
     * @return ?string سببُ الرفض
     */
    public static function refusal(string $module, object $target, array $evidence, \Closure $read): ?string
    {
        $project = self::project($module, $target, $read);
        $company = self::company($module, $target, $project, $read);
        foreach ($evidence as $e) {
            $row = $read($e['module'], $e['record_id']);
            if ($row === null) return 'دليلٌ لم يعد موجوداً';
            $itsProject = self::project($e['module'], $row, $read);
            $its = self::company($e['module'], $row, $itsProject, $read);
            if ($company !== null && $its !== null && $company !== $its) return 'دليلٌ من شركةٍ أخرى — رُفض الاقتراح';

            $linked = ($e['module'] === $module && $e['record_id'] === (string) $target->id)
                || in_array($e['record_id'], array_filter((array) $target, 'is_string'), true)
                || in_array((string) $target->id, array_filter((array) $row, 'is_string'), true)
                || ($project !== null && $project === $itsProject)
                || ($company !== null && $company === $its);
            if (! $linked) return 'دليلٌ لا صلةَ له بالسجلّ — رُفض الاقتراح';
        }

        return null;
    }

    private static function project(string $module, object $row, \Closure $read): ?string
    {
        if ($module === 'projects') return (string) $row->id;
        if (filled($row->project_id ?? null)) return (string) $row->project_id;
        $task = filled($row->task_id ?? null) ? $read('tasks', (string) $row->task_id) : null;

        return filled($task->project_id ?? null) ? (string) $task->project_id : null;
    }

    private static function company(string $module, object $row, ?string $project, \Closure $read): ?string
    {
        $col = hub_company_col($module);
        if ($col !== null && filled($row->{$col} ?? null)) return (string) $row->{$col};
        $p = $project === null || $module === 'projects' ? null : $read('projects', $project);
        $col = hub_company_col('projects');

        return $p !== null && $col !== null && filled($p->{$col} ?? null) ? (string) $p->{$col} : null;
    }
}
