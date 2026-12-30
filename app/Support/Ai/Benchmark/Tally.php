<?php

namespace App\Support\Ai\Benchmark;

use App\Models\AiBenchmarkCase;
use App\Models\AiModel;
use Illuminate\Support\Collection;

/**
 * نتيجةُ كلِّ نموذجٍ من أسئلتِه: كلُّ نسبةٍ ومعها عددُها وكم قد تكون صدفة. ولا درجةَ واحدةً تجمعها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Benchmark/BenchmarkTally.php
 */
final class Tally
{
    /**
     * @param  Collection<int, AiBenchmarkCase>  $cases
     * @return array<string, array{model: ?AiModel, of: int, waiting: int, failed: int, right: array{of: int, passed: int, share: ?float, margin: ?float}, measures: array<string, int>, cost: ?int, ms: ?int}> بمعرّفِ النموذج، الأصوبُ ثم الأقلُّ كلفة
     */
    public static function of(Collection $cases): array
    {
        $out = $cases->groupBy('model_id')->map(function (Collection $of): array {
            $asked = $of->where('state', 'asked');
            $ms = $asked->pluck('ms')->sort()->values();

            return [
                'model' => $of->first()?->model,
                'of' => $of->count(),
                'waiting' => $of->where('state', 'waiting')->count(),
                'failed' => $of->where('state', 'failed')->count(),
                'right' => Score::share($asked->count(), $asked->where('passed', true)->count()),
                'measures' => array_map(fn (string $m) => $asked->filter(fn (AiBenchmarkCase $c) => ($c->verdict ?? [])[$m] ?? false)->count(), array_combine(array_keys(Score::MEASURES), array_keys(Score::MEASURES))),
                'cost' => $asked->isEmpty() ? null : (int) round($asked->sum('cost_micro') / $asked->count()),
                'ms' => $ms->isEmpty() ? null : (int) $ms[intdiv($ms->count() - 1, 2)],
            ];
        })->all();
        uasort($out, fn (array $a, array $b) => [$b['right']['share'] ?? -1.0, $a['cost'] ?? PHP_INT_MAX] <=> [$a['right']['share'] ?? -1.0, $b['cost'] ?? PHP_INT_MAX]);

        return $out;
    }
}
