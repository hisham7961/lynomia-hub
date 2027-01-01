<?php

namespace App\Support\Connect\Shown;

use App\Models\Company;
use App\Models\Connect\ConnectManifest;
use App\Models\Connect\ConnectProposal;
use App\Models\User;
use App\Support\Connect\Build\Lines;
use App\Support\Connect\Build\StepForm;
use App\Support\Connect\Build\Steps;
use App\Support\Connect\Build\Words;
use App\Support\Connect\Build\Writers;
use App\Support\Fabric\Datasets\Datasets;

/** موصلٌ وهو يُكتب: خطواتُه وما ينقص كلَّ واحدةٍ منها، والخطوةُ المفتوحة، وما اقتُرح وينتظر شخصاً، ولماذا لا يُسلَّم بعد */
final class DraftPage
{
    /** @return array<string, mixed> */
    public static function of(ConnectProposal $one, User $reader, string $step = ''): array
    {
        $told = $one->told;
        $faults = Steps::problems(['key' => $one->key, 'version' => 1] + $told);
        $by = [];
        foreach ($faults as $fault) $by[$fault['step'] ?? Steps::SYSTEM][] = ['at' => $fault['at'], 'place' => Words::place($fault['at']), 'says' => Words::fault($fault['why'])];
        $names = Steps::names();
        $now = in_array($step, $names, true) ? $step : (array_values(array_filter($names, static fn (string $its): bool => isset($by[$its])))[0] ?? Steps::SYSTEM);
        $steps = [];
        foreach ($names as $its) $steps[$its] = Words::step($its) + ['faults' => count($by[$its] ?? []), 'is_empty' => array_filter(Steps::part($told, $its), static fn (mixed $part): bool => $part !== [] && $part !== null) === []];
        $may = Writers::holds($reader, $one->company_id) && $one->isOpen();
        $page = StepForm::of($told, $now);
        $people = People::of([...$one->authors, $one->created_by]);
        $waiting = count(Lines::waiting((array) $one->lines));
        $before = ConnectManifest::query()->where('key', $one->key)->orderByDesc('version')->first();

        return [
            'id' => $one->id, 'name' => (string) ($told['names']['ar'] ?? $one->key), 'short' => VersionPage::nameIn($one->key, $one->company_id), 'company' => (string) Company::query()->whereKey($one->company_id)->value('name_ar'), 'company_id' => $one->company_id,
            'state' => $one->state, 'said' => Words::of('proposal', $one->state), 'came_from' => Words::of('came_from', $one->came_from), 'became' => $one->became_id, 'lock' => $one->lock_version,
            'authors' => array_values(array_filter(array_map(static fn (string $id): ?string => $people[$id] ?? null, $one->authors))),
            'steps' => $steps, 'step' => $now, 'says' => $steps[$now]['says'], 'faults' => $by[$now] ?? [], 'faults_all' => count($faults),
            'fields' => self::withFaults($page['fields'], $by[$now] ?? []), 'rest' => $page['rest'],
            'datasets' => array_combine(array_keys(Datasets::all()), array_map(Words::dataset(...), array_keys(Datasets::all()))), 'asked' => array_keys((array) ($told['datasets'] ?? [])),
            'waiting' => $waiting, 'after' => $before?->version, 'may' => $may,
            'has_another' => ! $may || Writers::hasAnother($one->company_id, array_values(array_unique([...$one->authors, (string) $reader->id]))),
            'one_waits' => $before?->state === ConnectManifest::WAITING ? $before->id : null,
        ];
    }

    /**
     * الخطأُ عند حقله: حيث هو بعينه، أو فيما تحته.
     *
     * @param  array<string, list<array<string, mixed>>>  $fields
     * @param  list<array{at: string, place: string, says: string}>  $faults
     * @return array<string, list<array<string, mixed>>>
     */
    private static function withFaults(array $fields, array $faults): array
    {
        return array_map(static fn (array $those): array => array_map(static fn (array $field): array => $field + ['faults' => array_values(array_unique(array_column(array_filter($faults,
            static fn (array $one): bool => $one['at'] === $field['at'] || str_starts_with($one['at'], $field['at'].'.')), 'says')))], $those), $fields);
    }
}
