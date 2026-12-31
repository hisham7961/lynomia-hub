<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiRun;
use App\Models\AskTurn;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Platform\TwoPeople;

/** **من يقرأ المسودة ومن يحسمها.** يقرؤها من يرى مهمّتَها ويرى مصادرَها كلَّها الآن — لا من رآها ساعةَ كُتبت */
final class Drafts
{
    /** @param list<array<string, mixed>> $sources */
    public static function sourcesVisible(User $u, array $sources): bool
    {
        return $sources !== [] && AskMemory::answerVisible($u, new AskTurn(['sources' => $sources]));
    }

    public static function task(User $u, string $taskId): ?Task
    {
        if (hub_is_client($u) || ! hub_can($u, 'tasks', 'v')) return null;

        return hub_scope(Task::query()->whereKey($taskId), 'tasks', $u)->first();
    }

    /** `task` لمهامَّ كثيرةٍ باستعلامٍ واحد @param iterable<string> $ids @return array<string, Task> ما يراه منها */
    public static function tasks(User $u, iterable $ids): array
    {
        $ids = collect($ids)->filter()->unique()->values();
        if ($ids->isEmpty() || hub_is_client($u) || ! hub_can($u, 'tasks', 'v')) return [];

        return hub_scope(Task::query()->tap(fn ($q) => $q->whereIn('id', $ids)), 'tasks', $u)->get()->keyBy('id')->all();
    }

    public static function readable(User $u, AiRun $r): bool
    {
        return $r->result !== null && Acting::inCompany($u, $r->company_id) && self::task($u, $r->task_id) !== null && self::sourcesVisible($u, (array) $r->result_sources);
    }

    /**
     * `readable` لجولاتٍ كثيرةٍ معاً: المهامُّ باستعلامٍ واحد، والمصدرُ المكرَّرُ يُسأل عنه مرّة.
     *
     * @param  iterable<AiRun>  $runs
     * @return array<string, true> معرّفاتُ ما يقرؤه
     */
    public static function readableAmong(User $u, iterable $runs): array
    {
        $runs = collect($runs)->filter(fn (AiRun $r) => $r->result !== null && Acting::inCompany($u, $r->company_id));
        $tasks = self::tasks($u, $runs->pluck('task_id'));
        $seen = $out = [];
        foreach ($runs as $r) {
            if (! isset($tasks[$r->task_id]) || (array) $r->result_sources === []) continue;
            $ok = true;
            foreach ((array) $r->result_sources as $s) $ok = $ok && ($seen[md5((string) json_encode($s))] ??= self::sourcesVisible($u, [$s]));
            if ($ok) $out[$r->id] = true;
        }

        return $out;
    }

    /** لماذا لا يحسمها؟ null = يحسمها @param ?bool $readable من `readableAmong` حين تُسأل عن كثيرةٍ معاً */
    public static function cannotDecide(User $u, AiRun $r, ?bool $readable = null): ?string
    {
        if (! TwoPeople::isPerson($u) || ! ($readable ?? self::readable($u, $r))) return 'لا ترى هذه المسودة أو مصادرها';
        if (! hub_can($u, 'tasks', 'e')) return 'قبول الناتج أو إعادته يحتاج تعديل المهام';

        return hub_needs_approval($u, 'tasks', 'e') ? 'تعديل المهام في دورك يمرّ بالموافقات، فليحسمها غيرك' : null;
    }

    /** قبولُها يُكمل المهمّة، فلا يقبلها من حقلُ الحالة للقراءة في دوره. وله أن يعيدها */
    public static function cannotFinish(User $u): ?string
    {
        return hub_field_mode($u, 'tasks', (string) (hub_status_field('tasks')['key'] ?? 'status')) === '' ? null : 'حقل الحالة للقراءة فقط في دورك، فلا تُكمل المهمة';
    }

    /** المهاراتُ التي بُنيت عليها، بأسمائها ورابطِ كلٍّ @return list<array{n:int, label:string, url:?string}> */
    public static function sources(AiRun $r): array
    {
        $out = [];
        foreach (array_values((array) $r->result_sources) as $i => $s) {
            $url = $s['measured'][0]['source'] ?? null;
            $out[] = ['n' => $i + 1, 'label' => Roles::skill((string) ($s['tool'] ?? '')), 'url' => is_string($url) ? hub_safe_url($url) : null];
        }

        return $out;
    }
}
