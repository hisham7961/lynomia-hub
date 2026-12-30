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

    public static function readable(User $u, AiRun $r): bool
    {
        return $r->result !== null && Acting::inCompany($u, $r->company_id) && self::task($u, $r->task_id) !== null && self::sourcesVisible($u, (array) $r->result_sources);
    }

    /** لماذا لا يحسمها؟ null = يحسمها */
    public static function cannotDecide(User $u, AiRun $r): ?string
    {
        if (! TwoPeople::isPerson($u) || ! self::readable($u, $r)) return 'لا ترى هذه المسودة أو مصادرها';
        if (! hub_can($u, 'tasks', 'e')) return 'قبول الناتج أو إعادته يحتاج تعديل المهام';

        return hub_needs_approval($u, 'tasks', 'e') ? 'تعديل المهام في دورك يمرّ بالموافقات، فليحسمها غيرك' : null;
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
