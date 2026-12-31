<?php

namespace App\Support\Connect\Files\Shapes;

use App\Support\Connect\Files\Kinds\Kind;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Kinds\Labels;
use App\Support\Connect\Files\TableFile;
use App\Support\Connect\Files\Unwelcome;
use App\Support\Connect\Files\Written\Amounts;
use App\Support\Connect\Files\Written\WrittenDays;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use Illuminate\Support\Arr;

/**
 * ما تعنيه أعمدةُ جدولٍ في الأرجح، من أسمائها وكيف كُتبت خلاياها. قواعدُ بسيطة، واقتراحٌ لا غير: يؤكّده شخص، وما لا تحسمه
 * القواعدُ يُترك مفتوحاً ويُقال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Shapes/Proposal.php
 */
final class Proposal
{
    private const NUMBERS = ['money', 'rate', 'quantity', 'decimal'];

    private const MOST_WORDS = 60;

    /** @var array<string, string> اسمُ العمود كما يُقارن => كما يقف هناك */
    private array $there = [];

    /** @var list<string> أعمدةٌ لا يُقرأ منها شيءٌ أبداً */
    private array $leftOut = [];

    /**
     * @param  list<string>  $headings
     * @param  list<array<string, string>>  $sample  أوّلُ أسطر الجدول
     */
    public function __construct(private readonly array $headings, private readonly array $sample)
    {
        foreach ($headings as $heading) {
            if (Unwelcome::byItsHeading($heading) || $this->holdsCards($heading)) $this->leftOut[] = $heading;
            else $this->there[TableFile::plain($heading)] ??= $heading;
        }
    }

    /** @return list<string> */
    public function leftOut(): array
    {
        return $this->leftOut;
    }

    /** النوعُ الذي في هذا الجدول أكثرُ أعمدته. وnull حيث لا يجد نوعٌ مجهّزٌ كلَّ ما يلزمه */
    public function likeliest(): ?Kind
    {
        [$best, $most] = [null, 0];
        foreach (Kinds::all() as $kind) {
            if (! $kind->isPrepared) continue;

            $shape = $this->for($kind);
            // قد تبقى كتابةُ أيّامه ومبالغه مفتوحة. وما لا غنى له عنه لا يبقى
            if (array_diff($shape->problems(), ['days_not_settled', 'amounts_not_settled']) !== [] || array_diff($kind->needs, array_keys($shape->columns)) !== []) continue;

            $fits = count($shape->used());
            if ($fits > $most && $fits >= 3) [$best, $most] = [$kind, $fits];
        }

        return $best;
    }

    public function for(Kind $kind, ?int $sheet = null): Shape
    {
        $dataset = Datasets::get($kind->dataset);
        $used = $columns = [];
        $key = null;

        if ($kind->number !== null && $kind->number !== Kind::TOGETHER) {
            $heading = $this->named([...Kinds::numbers($kind->number === 'line'), ...Kinds::names($kind->number === 'line' ? 'key' : $kind->number)], $used);
            if ($heading !== null) $key = ['from' => [$heading]];
            elseif (in_array('key', $kind->asks, true)) $key = ['asked' => true];
        }

        foreach (array_keys($kind->columns) as $name) {
            $its = $used;
            $told = $this->column($dataset, $dataset->fields[$name], Kinds::names($name), $its);

            // ما يُؤخذ النوعُ عليه لا يقول غيرَه إلا كلماتٌ معروفة: للأسطر المجتمعة غالباً حالٌ لها ليست حالَ المستند
            if ($told !== null && isset($kind->fixed[$name]) && $kind->children !== [] && $dataset->fields[$name]->type === 'one_of' && ! isset($told['words'])) $told = null;
            else $used = $its;

            if ($told !== null && isset($kind->fixed[$name]) && Kinds::wordsOf($dataset->key, $name) !== []) unset($told['else']);

            if ($told !== null) $columns[$name] = $told;
            elseif (in_array($name, $kind->asks, true)) $columns[$name] = ['asked' => true];
        }
        foreach ($kind->fixed as $name => $is) $columns[$name] ??= ['is' => $is];

        if ($kind->number === Kind::TOGETHER) $key = self::together($kind, $columns);

        $children = $this->children($kind, $dataset);
        $columns = self::summed($kind, $columns, $children);

        $shape = new Shape($kind->dataset, $this->headings, $columns, $children, $key, sheet: $sheet);

        return new Shape($kind->dataset, $this->headings, $columns, $children, $key, $this->waysOf($shape, true), $this->waysOf($shape, false), sheet: $sheet);
    }

    /**
     * ما يرقّم سطراً لا رقمَ له: ما يقوله عن نفسه مجتمعاً.
     *
     * @param  array<string, array<string, mixed>>  $columns
     * @return array{from: list<string>}|null
     */
    public static function together(Kind $kind, array $columns): ?array
    {
        $said = array_filter(array_map(static fn (string $name): ?string => $columns[$name]['from'][0] ?? null, Shape::NATURAL[$kind->dataset]));

        return $said === [] ? null : ['from' => array_values($said)];
    }

    /**
     * ومبلغٌ للمستند كلِّه لا يقوله عمودٌ هو جمعُ أسطره، حيث توجد الأسطرُ التي يُجمع منها.
     *
     * @param  array<string, array<string, mixed>>  $columns
     * @param  list<array{dataset: string, columns: array<string, array<string, mixed>>}>  $children
     * @return array<string, array<string, mixed>>
     */
    public static function summed(Kind $kind, array $columns, array $children): array
    {
        foreach ($kind->sums as $name => $of) {
            $of = is_array($of) ? $of : ['sum' => $of];
            [$part, $field] = explode('.', $of['sum']);
            $isThere = static fn (array $child): bool => isset($child['columns'][$field]) && $child['dataset'] === $part && (! isset($of['of']) || ($child['columns']['kind']['is'] ?? null) === $of['of']);
            if (! isset($columns[$name]) && Arr::some($children, $isThere)) $columns[$name] = $of;
        }

        return $columns;
    }

    /** @return list<array{dataset: string, columns: array<string, array<string, mixed>>}> */
    private function children(Kind $kind, Dataset $dataset): array
    {
        $children = [];
        foreach ($kind->children as $child) {
            $below = $dataset->children[$child['dataset']];
            $its = $own = [];

            foreach ($child['columns'] as $name => $of) {
                $taken = ($of[2]['again'] ?? false) === true ? [] : $own;
                $told = $this->column($below, $below->fields[$name], array_map(TableFile::plain(...), $of[0]), $taken);
                $own += $taken;
                if ($told !== null) $its[$name] = isset($told['from'], $of[2]) ? $this->alsoSaid($told, $of[2]) : $told;
            }

            // العنوانُ يقول رقمُ أيِّ شيءٍ تحته
            $is = $child['about'][TableFile::plain($its['for_key']['from'][0] ?? '')] ?? null;
            $fixed = $is === null ? $child['fixed'] : ['for_kind' => $is] + $child['fixed'];

            // التابعُ موجودٌ حيث توجد أعمدتُه اللازمة: جدولٌ بلا رسومٍ لا رسومَ فيه
            if ($its !== [] && array_diff($below->required(), array_keys($its), array_keys($fixed), ['currency']) === []) {
                $children[] = ['dataset' => $child['dataset'], 'columns' => [...array_map(static fn (mixed $is): array => ['is' => $is], $fixed), ...$its]];
            }
        }

        return $children;
    }

    /**
     * كيف كُتبت أيّامُ الأعمدة المستعملة أو مبالغُها، حيث لا يترك ما يقف فيها إلا طريقةً واحدة.
     *
     * @return list<string> الطرقُ الممكنة
     */
    public function possible(Shape $shape, bool $areDays): array
    {
        $said = [];
        foreach (self::columnsOf($shape, $areDays) as $heading) foreach ($this->sample as $cells) $said[] = $cells[$heading] ?? '';

        return ($areDays ? WrittenDays::waysOf($said) : Amounts::waysOf($said))['fits'];
    }

    private function waysOf(Shape $shape, bool $areDays): ?string
    {
        $ways = $this->possible($shape, $areDays);

        return count($ways) === 1 ? $ways[0] : null;
    }

    /** @return list<string> الأعمدةُ التي يقرأ منها الشكلُ أيّاماً أو مبالغ */
    public static function columnsOf(Shape $shape, bool $areDays): array
    {
        $types = $areDays ? ['day', 'moment'] : self::NUMBERS;
        $dataset = Datasets::get($shape->dataset);
        $found = [];
        foreach ([[$dataset, $shape->columns], ...array_map(static fn (array $child): array => [$dataset->children[$child['dataset']] ?? $dataset, $child['columns']], $shape->children)] as [$one, $columns]) {
            foreach ($columns as $field => $told) if (in_array(($one->fields[$field] ?? null)?->type, $types, true)) $found = [...$found, ...Shape::headingsOf(array_diff_key($told, ['side' => true]))];
        }

        return array_values(array_unique($found));
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, true>  $used
     * @return array<string, mixed>|null
     */
    private function column(Dataset $dataset, Field $field, array $names, array &$used): ?array
    {
        // عمودان لما دخل ولما خرج يقولان أكثرَ من ثالثٍ يعيدهما بلا إشارة
        if ($dataset->key === 'movements' && $field->key === 'amount') {
            $sides = [$this->named(Kinds::names('in'), $used), $this->named(Kinds::names('out'), $used)];
            if ($sides[0] !== null && $sides[1] !== null) return ['in' => $sides[0], 'out' => $sides[1]];
        }

        $heading = $this->named($names, $used);
        if ($heading === null) return null;

        // ومبلغٌ بجانبه عمودٌ لا يقول إلا مدين ودائن إشارتُه هناك
        if ($dataset->key === 'movements' && $field->key === 'amount') {
            $side = Sides::columnAmong(array_values(array_diff($this->there, [$heading])), fn (string $one): array => array_column($this->sample, $one));
            if ($side !== null) return ['from' => [$heading], 'side' => $side];
        }

        return ['from' => [$heading]] + ($field->type === 'one_of' ? self::explained($field, $dataset, array_column($this->sample, $heading)) : []);
    }

    /**
     * ما يعرفه النوعُ المجهّزُ فوق اسم العمود: الكلماتُ التي يكتبها المزوّدون فيه، وأين يُقال الشيءُ نفسُه في سطرٍ يتركه فارغاً.
     *
     * @param  array<string, mixed>  $told
     * @param  array{words?: array<string, string>, or?: list<string>, plus?: list<string>, minus?: bool}  $more
     * @return array<string, mixed>
     */
    private function alsoSaid(array $told, array $more): array
    {
        $there = fn (array $names): array => array_values(array_filter(array_map(fn (string $name): ?string => $this->there[TableFile::plain($name)] ?? null, $names)));
        $told['from'] = array_values(array_unique([...$told['from'], ...$there($more['or'] ?? [])]));
        $plus = $there($more['plus'] ?? []);
        if ($plus !== []) $told['plus'] ??= $plus[0];
        if (($more['minus'] ?? false) === true) $told['minus'] ??= true;

        return isset($more['words']) ? ['words' => [...$more['words'], ...$told['words'] ?? []]] + $told : $told;
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, true>  $used
     */
    private function named(array $names, array &$used): ?string
    {
        foreach ($names as $name) {
            if (isset($this->there[$name]) && ! isset($used[$name])) {
                $used[$name] = true;

                return $this->there[$name];
            }
        }

        return null;
    }

    /**
     * أيُّ كلمةٍ في الجدول أيُّ كلماتنا، في الأرجح.
     *
     * @param  array<int, string>  $there  ما يقف في العمود
     * @return array{words?: array<string, string>, else?: string}
     */
    public static function explained(Field $field, Dataset $dataset, array $there): array
    {
        $ours = Kinds::wordsOf($dataset->key, $field->key);
        foreach ($field->words as $word) {
            $ours[TableFile::plain(str_replace('_', ' ', $word))] = $word;
            foreach (Labels::BOTH as $language) $ours[TableFile::plain(Labels::word($dataset->key, $field->key, $word, $language))] ??= $word;
        }

        $words = [];
        foreach (array_unique(array_filter($there, static fn (string $said): bool => trim($said) !== '')) as $said) {
            $plain = TableFile::plain($said);
            if (isset($ours[$plain]) && count($words) < self::MOST_WORDS) $words[mb_substr(trim($said), 0, 120)] = $ours[$plain];
        }
        $else = array_values(array_intersect(['unknown', 'other'], $field->words))[0] ?? null;

        return ($words === [] ? [] : ['words' => $words]) + ($else === null ? [] : ['else' => $else]);
    }

    private function holdsCards(string $heading): bool
    {
        $cells = array_filter(array_column($this->sample, $heading), static fn (string $said): bool => trim($said) !== '');

        return Unwelcome::byItsCells(count(array_filter($cells, Unwelcome::isACard(...))), count($cells));
    }
}
