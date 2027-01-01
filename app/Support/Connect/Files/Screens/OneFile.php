<?php

namespace App\Support\Connect\Files\Screens;

use App\Models\Connect\ConnectImport;
use App\Models\User;
use App\Support\Connect\Files\ClosedPeriod;
use App\Support\Connect\Files\Format;
use App\Support\Connect\Files\Kinds\Labels;
use App\Support\Connect\Files\Kinds\Template;
use App\Support\Connect\Files\Looks;
use App\Support\Connect\Files\Sample;
use App\Support\Connect\Files\Sentences;
use App\Support\Connect\Files\Stands;
use App\Support\Connect\Files\Takes;
use App\Support\Connect\Files\WhoSees;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\FactScope;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * ما يُعرض من ملفٍّ على صفحته، ولمن. أنّه جاء وكم سطراً فيه يراه من يحضر الملفّات، وما وُجد فيه لمن يقرأ ما هو عنه، وأسطرُه كما هي
 * لمن يقوله {@see WhoSees}. وما لا يراه القارئُ لا يصل إلى القالب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Controllers/Api/V1/Enterprise/Files/FileController.php (whole)
 */
final readonly class OneFile
{
    /** ما يُكتب من اليسار أينما وقف */
    private const FIGURES = ['money', 'rate', 'quantity', 'decimal', 'integer', 'day', 'moment', 'key', 'code', 'currency', 'country'];

    /** كم طريقاً تُعرض معاً */
    private const WAYS_AT_ONCE = 12;

    /** ما قد يُسترجع */
    private const MAY_GO = [ConnectImport::TAKEN, ConnectImport::STOPPED];

    public function __construct(private Sample $sample, private Stands $stands) {}

    /**
     * @param  bool  $showsColumns  طلب الشخصُ معنى الأعمدة، وليس فيها ما يلزمه بعد
     * @param  array<string, mixed>  $old  ما أرسله ورُدّ إليه
     * @param  int  $waysAt  أيُّ صفحةٍ ممّا يُسترجع معه
     * @return array<string, mixed>
     */
    public function of(ConnectImport $import, User $reader, bool $showsColumns = false, array $old = [], int $waysAt = 1): array
    {
        [$found, $waits, $isATable] = [$import->found, $import->state === ConnectImport::LOOKED, ! Format::isAStatement($import->format)];
        [$mayRead, $maySay] = [WhoSees::whatItIsAbout($reader, $import), WhoSees::maySayWhatItIs($reader, $import)];
        $findings = $found['findings'] ?? [];
        $isThere = $import->file_path !== null && $import->kept_until?->isPast() !== true;

        // معنى الأعمدة يقوله من يرى أسطرَها. ويُفتح بنفسه حيث لا يمضي الملفُّ بغيره
        $mayExplain = $waits && $isThere && $isATable && $maySay;
        $needsColumns = array_intersect(['shape_needed', 'headings_changed'], array_column($findings, 'code')) !== [];
        $table = $mayExplain && ($needsColumns || $showsColumns) ? $this->sample->raw($import) : null;
        $columns = $table === null ? null : Columns::of($import, $table, $old);
        $sample = $mayRead ? $this->sample->of($import, FactScope::seesBankWords($reader)) : null;

        return [
            ...Brief::of($import, $mayRead),
            'is_statement' => ! $isATable, 'may_read' => $mayRead, 'digest' => $mayRead ? $import->looked_digest : null, 'kept_until' => $waits || $import->state === ConnectImport::STOPPED ? $import->kept_until : null, 'is_late' => $import->file_path !== null && $import->kept_until?->isPast() === true,
            'file_gone_at' => $import->file_gone_at, 'stopped_at' => $found['stopped_at'] ?? null,
            'undo' => $mayRead && in_array($import->state, self::MAY_GO, true) ? $this->undo($import, $waysAt) : null,
            'may' => [
                'take' => $mayRead && $isThere && $import->looked_digest !== null && ($waits || $import->state === ConnectImport::STOPPED),
                'let_go' => in_array($import->state, [ConnectImport::LOOKING, ConnectImport::LOOKED], true), 'explain' => $mayExplain, 'say' => $waits && $isThere && $maySay,
            ],
            // سببٌ كتبه شخصٌ يتكلّم عمّا في الملفّ
            'findings' => self::findings($mayRead ? $findings : []), 'because' => $mayRead ? $import->told['because'] ?? null : null, 'undone_because' => $mayRead ? $import->undone_because : null,
            'accounts' => $mayRead && $maySay && $waits && count($found['accounts'] ?? []) > 1 ? $found['accounts'] : [], 'account_is' => $mayRead ? $import->told['account'] ?? null : null,
            'statements' => $mayRead ? array_map(static fn (array $one): array => array_diff_key($one, ['account' => true]), $found['sections'] ?? []) : [],
            'seen' => isset($found['seen']) ? self::seen($found['seen'], $mayRead) : null, 'sample' => $sample === null ? null : self::shown($import, $sample),
            'needs_columns' => $mayExplain && $needsColumns, 'table' => $table, 'columns' => $columns,
            'asked' => $waits && $isThere && $maySay ? self::asked($import, $columns['asked'] ?? $found['asked'] ?? [], $old) : [],
            'at' => ['kind' => $import->kind, 'headings_at' => $found['headings_at'] ?? null, 'sheet' => $found['sheet'] ?? null, 'has_lines' => $import->format !== Format::JSON, 'has_sheets' => $import->format === Format::XLSX],
        ];
    }

    /**
     * ما يذهب بالضغط، قبل أن يُضغط: ما بقي ممّا انقطع استرجاعُه، والطرقُ التي يكفي أيٌّ منها حيث لا يُسترجع هذا وحدَه، وكم في كلٍّ منها
     * ممّا لا خلافَ فيه، وكم وقع في فترةٍ أُقفلت. وحيث ذهب واحدٌ من ملفّاتها بغير هذا فالسؤالُ يُعاد من أوّله.
     *
     * @param  int  $at  أيُّ صفحةٍ من الطرق
     * @return array{begun: bool, named: array<int, array{name: string, at: ?CarbonImmutable}>, rows: int, closed: int, through: ?string, what: 'line'|'movement', many: int, is_cut: bool, at: int, pages: int, ways: list<array{value: string, files: array<int, array{name: string, at: ?CarbonImmutable}>, stays: list<string>, sure: int, closed: int}>}
     */
    private function undo(ConnectImport $import, int $at): array
    {
        [$through, $source, $hasBegun, $its, $dataset] = [ClosedPeriod::through($import), $import->source, Takes::hasBegunToGo($import), (int) $import->id, (string) $import->dataset];
        $with = $hasBegun ? array_values(array_map(intval(...), $import->done[Takes::WITH] ?? [])) : [];
        [$ways, $disputed] = [$import->found['ways'] ?? [], $import->found['alike'] ?? []];
        $asked = array_values(array_unique(array_merge([], ...$ways)));
        $files = [];
        foreach ($with === [] && $asked === [] ? [] : ConnectImport::where('connect_source_id', $import->connect_source_id)->where('company_id', $import->company_id)->whereKey([...$with, ...$asked])->whereIn('state', self::MAY_GO)->orderBy('id')->get() as $one) $files[(int) $one->id] = ['name' => (string) $one->file_name, 'at' => $one->taken_at?->toImmutable()];
        $named = array_intersect_key($files, array_flip($with));
        if (array_diff($asked, array_keys($files)) !== []) $ways = [];

        // ولا يُعدّ إلا ما يُقال: كلُّ عدٍّ يمرّ على الملفّ كلِّه
        $count = fn (array $gone, array $of, array $but, ?string $upTo): int => $source === null || $dataset === '' ? 0 : $this->stands->leaving($source, $dataset, $gone, $of, $but, $upTo);
        [$all, $left, $pages] = [[$its, ...$with], [$its, ...array_keys($named)], max(1, (int) ceil(count($ways) / self::WAYS_AT_ONCE))];
        $at = max(1, min($at, $pages));

        return [
            'begun' => $hasBegun, 'named' => $named, 'rows' => $hasBegun ? $count($all, $left, [], null) : 0, 'closed' => $through === null ? 0 : $count($all, $left, [], $through), 'through' => $through,
            'what' => $dataset === 'movements' ? 'movement' : 'line', 'many' => count($ways), 'is_cut' => $ways !== [] && ($import->found['ways_cut'] ?? false), 'at' => $at, 'pages' => $pages,
            'ways' => array_map(static fn (array $way): array => [
                'value' => implode(',', $way), 'files' => array_intersect_key($files, array_flip($way)), 'stays' => array_values(array_column(array_diff_key(array_intersect_key($files, array_flip($asked)), array_flip($way)), 'name')),
                'sure' => $count([...$all, ...$way], $way, $disputed, null), 'closed' => $through === null ? 0 : $count([...$all, ...$way], $way, [], $through),
            ], array_slice($ways, ($at - 1) * self::WAYS_AT_ONCE, self::WAYS_AT_ONCE)),
        ];
    }

    /**
     * ما وُجد، بما يفعله. وما قيل عن شيءٍ واحدٍ أكثرَ من مرّةٍ يقف معاً، فمن يؤكّده يؤكّده كلَّه.
     *
     * @param  list<array{code: string, level: string, with: array<string, mixed>}>  $findings
     * @return array<string, array{label: string, all: array<string, list<string>>}>
     */
    private static function findings(array $findings): array
    {
        $levels = [];
        foreach ([Looks::STOPS, Looks::ASKS, Looks::SAYS] as $level) {
            $all = [];
            foreach ($findings as $one) if ($one['level'] === $level) $all[$one['code']][] = Sentences::finding($one);
            if ($all !== []) $levels[$level] = ['label' => Sentences::of('levels', $level), 'all' => $all];
        }

        return $levels;
    }

    /**
     * كم فيه يراه من يحضر الملفّات. ولماذا رُدّ كلُّ سطرٍ لمن يقرأ ما هو عنه.
     *
     * @param  array<string, mixed>  $seen
     * @return array{read: int, fresh: int, there: int, refused: int, lines: list<array{line: int, field: ?string, why: string}>}
     */
    private static function seen(array $seen, bool $mayRead): array
    {
        $there = array_sum(array_column($seen['datasets'], 'there'));

        return [
            'read' => $seen['read'], 'fresh' => max(0, array_sum(array_column($seen['datasets'], 'rows')) - $there), 'there' => $there, 'refused' => $seen['refused'],
            'lines' => $mayRead ? array_map(static fn (array $one): array => ['line' => $one['line'], 'field' => $one['field'] === null ? null : Labels::field($one['field']), 'why' => Sentences::line($one['why'])], $seen['lines']) : [],
        ];
    }

    /**
     * أوّلُ الأسطر كما ستدخل، بكلماتٍ تُقرأ. وnull ما لا يراه هذا القارئ.
     *
     * @param  array{columns: list<string>, rows: list<array{line: int, values: array<string, ?string>}>}  $sample
     * @return array{columns: array<string, array{label: string, is_figure: bool}>, rows: list<array{line: int, values: array<string, ?string>}>}
     */
    private static function shown(ConnectImport $import, array $sample): array
    {
        $dataset = Datasets::get((string) $import->dataset);
        $zone = $import->source->zone ?? 'UTC';
        $said = static function (string $field, ?string $value) use ($dataset, $zone): ?string {
            return $value === null ? null : match ($dataset->fields[$field]->type) {
                'money' => Money::group($value),
                'one_of' => Labels::word($dataset->key, $field, $value),
                'flag' => $value === '1' ? 'نعم' : 'لا',
                'moment' => CarbonImmutable::parse($value, 'UTC')->setTimezone($zone)->format('Y-m-d H:i'),
                default => $value,
            };
        };
        $columns = [];
        foreach ($sample['columns'] as $field) $columns[$field] = ['label' => Labels::field($field), 'is_figure' => in_array($dataset->fields[$field]->type, self::FIGURES, true)];

        return ['columns' => $columns, 'rows' => array_map(static fn (array $row): array => [
            'line' => $row['line'], 'values' => array_combine(array_keys($row['values']), array_map($said, array_keys($row['values']), array_values($row['values']))),
        ], $sample['rows'])];
    }

    /**
     * ما لا يذكره الجدولُ فيكتبه شخص.
     *
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $old
     * @return array<string, array{label: string, type: string, words: array<string, string>, is: string}>
     */
    private static function asked(ConnectImport $import, array $fields, array $old): array
    {
        $dataset = $import->dataset === null ? null : Datasets::get($import->dataset);
        $all = [];
        foreach ($fields as $key) {
            $field = $key === 'key' ? null : $dataset?->fields[$key] ?? null;
            if ($field === null && $key !== 'key') continue;

            $is = $old['given'][$key] ?? $import->told['given'][$key] ?? '';
            $all[$key] = ['label' => Labels::field($key), 'type' => $field->type ?? 'key', 'words' => $field === null || $dataset === null ? [] : Template::words($dataset->key, $field), 'is' => is_string($is) ? $is : ''];
        }

        return $all;
    }
}
