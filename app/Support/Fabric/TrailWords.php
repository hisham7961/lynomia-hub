<?php

namespace App\Support\Fabric;

use App\Models\User;
use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Reconcile\CaseDesk;

/** ما كتبه قرارٌ بين المصادر في سجلّ التدقيق، على الشركة: مبلغُه وسببُه يقرؤهما من يرى مجالَه، وغيرُه يعرف أنّ قراراً كان */
final class TrailWords
{
    /**
     * @param  array<string, mixed>  $said  ما في القيد
     * @return list<string> ما لا يُقال منها لهذا القارئ
     */
    public static function hidden(?string $module, array $said, ?User $u): array
    {
        if ($module !== 'companies') return [];
        // المبلغُ لمن يرى طرفيه، والسببُ لمن يرى المستنداتِ الماليّة التي هو عنها
        [$amount, $words] = match (true) {
            isset($said['case'], $said['kind']) => [$areas = CaseDesk::AREAS[$said['kind']] ?? ['selling', 'payments', 'bank'], array_slice($areas, 0, 1)],
            isset($said['fact'], $said['sources']) => [[], [Facts::ALL[$said['fact']]['area'] ?? 'selling']],
            isset($said['dataset']) => [[], [(Datasets::all()[$said['dataset']] ?? null)->area ?? 'selling']],
            default => [[], []],
        };
        $isShut = static fn (array $areas): bool => array_filter($areas, static fn (string $area): bool => FactScope::denied($area, $u) !== null) !== [];

        return [...($isShut($amount) ? ['difference'] : []), ...($isShut($words) ? ['why', 'sources'] : [])];
    }
}
