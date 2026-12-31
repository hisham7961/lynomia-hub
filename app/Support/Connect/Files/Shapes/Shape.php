<?php

namespace App\Support\Connect\Files\Shapes;

use App\Support\Connect\Files\CharacterSet;
use App\Support\Connect\Files\TableFile;
use App\Support\Connect\Files\Unwelcome;
use App\Support\Connect\Files\Written\Amounts;
use App\Support\Connect\Files\Written\WrittenDays;
use App\Support\Fabric\CanonicalJson;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use DateTimeZone;
use Illuminate\Support\Arr;

/**
 * معنى أعمدة جدول: أيُّها أيُّ حقلٍ من نوع، وكيف كُتبت أيّامُه ومبالغُه.
 *
 * ويُقال الحقلُ بإحدى هذه: `from` عمودٌ (أو أوّلُ واحدٍ من عدّةٍ يقول شيئاً) ومعه `words` تقف عن كلماتنا و`else`؛ و`in` و`out`
 * عمودان يُملأ أحدُهما؛ و`side` عمودٌ بجانب مبلغٍ يقول مدين أو دائن؛ و`is` واحدٌ في كلِّ صفّ؛ و`asked` يقوله شخصٌ لكلِّ ملفّ؛ و`sum` لمبلغٍ لا يقف في مكانٍ وهو جمعُ حقلٍ من
 * أسطره. والتوابعُ صفٌّ أو أكثر يأتي به كلُّ سطر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Shapes/Shape.php
 */
final readonly class Shape
{
    public const VERSION = 1;

    /** ما يجعل الصفَّ هو نفسَه في الملفّ التالي أيضاً، حيث لا يرقّمه عمود */
    public const NATURAL = [
        'movements' => ['booked_on', 'amount', 'currency', 'reference'],
        'balances' => ['at', 'kind', 'currency'],
        'listings' => ['product_key', 'variant_key', 'place'],
        'stock' => ['on_day', 'place_key', 'product_key', 'sku', 'lot'],
        'defects' => ['on_day', 'sku', 'lot', 'supplier_key', 'kind', 'stage'],
        'ad_days' => ['on_day', 'campaign_key', 'set_key', 'ad_key', 'country', 'placement', 'device', 'currency'],
        'web_days' => ['on_day', 'source', 'medium', 'campaign', 'channel', 'country', 'device'],
        'search_days' => ['on_day', 'page', 'query', 'country', 'device'],
        'cost_lines' => ['on_day', 'to_day', 'service', 'project_key', 'resource_key', 'category', 'region', 'unit', 'currency', 'kind', 'bill'],
        'usage_days' => ['on_day', 'measure', 'project_key', 'resource_key', 'plan_key', 'model', 'platform', 'country'],
        'service_checks' => ['on_day', 'service_key'],
        'case_events' => ['process', 'case_key', 'activity', 'at'],
        'ledger_balances' => ['on_day', 'account_code', 'currency'],
    ];

    /** ما يقول اليومَ أجزاءً: تُجمع صفوفُه كلُّها، فلا يُقطع إلا بطريقةٍ واحدة */
    public const IN_PARTS = ['ad_days', 'web_days', 'search_days'];

    /** سطران يقولان الشيءَ نفسَه شيئان هنا، لا واحدٌ كُتب مرّتين */
    public const MAY_REPEAT = ['movements', 'cost_lines', 'case_events'];

    /**
     * @param  list<string>  $headings  أعمدةُ الجدول الذي صُنع له
     * @param  array<string, array<string, mixed>>  $columns  بالحقل
     * @param  list<array{dataset: string, columns: array<string, array<string, mixed>>}>  $children
     * @param  ?array<string, mixed>  $key  الأعمدةُ التي ترقّم الصفَّ (`from`، كلُّها معاً)، أو `asked`
     * @param  ?int  $sheet  الورقةُ حيث اختارها شخصٌ من بين أوراق المصنَّف
     */
    public function __construct(
        public string $dataset,
        public array $headings,
        public array $columns,
        public array $children = [],
        public ?array $key = null,
        public ?string $days = null,
        public ?string $amounts = null,
        public ?string $currency = null,
        public ?string $zone = null,
        public ?int $sheet = null,
        public ?string $letters = null,
    ) {}

    /** @param  array<string, mixed>  $body  كما يرسله طلبٌ أو يحفظه جدول. وما كان من نوعٍ آخرَ فكأنّه ليس فيه */
    public static function of(array $body): self
    {
        $columns = static fn (mixed $told): array => array_filter(is_array($told) ? $told : [], is_array(...));
        $text = static fn (string $name): ?string => is_string($body[$name] ?? null) && $body[$name] !== '' ? $body[$name] : null;

        return new self(
            dataset: (string) $text('dataset'),
            headings: array_values(array_filter(is_array($body['headings'] ?? null) ? $body['headings'] : [], is_string(...))),
            columns: $columns($body['columns'] ?? null),
            children: array_values(array_map(static fn (array $one): array => ['dataset' => is_string($one['dataset'] ?? null) ? $one['dataset'] : '', 'columns' => $columns($one['columns'] ?? null)], $columns($body['children'] ?? null))),
            key: is_array($body['key'] ?? null) && $body['key'] !== [] ? $body['key'] : null,
            days: $text('days'), amounts: $text('amounts'), currency: $text('currency'), zone: $text('zone'),
            sheet: is_int($body['sheet'] ?? null) ? $body['sheet'] : null, letters: $text('letters'),
        );
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return [
            'version' => self::VERSION, 'dataset' => $this->dataset, 'headings' => $this->headings, 'columns' => $this->columns, 'children' => $this->children, 'key' => $this->key,
            'days' => $this->days, 'amounts' => $this->amounts, 'currency' => $this->currency, 'zone' => $this->zone, 'sheet' => $this->sheet, 'letters' => $this->letters,
        ];
    }

    /** أهو الشكلُ نفسُه؟ ببصمته لا بنصّه: قاعدةُ البيانات تعيد ترتيبَ مفاتيح JSON */
    public function isTheSameAs(self $other): bool
    {
        return CanonicalJson::digest($this->body()) === CanonicalJson::digest($other->body());
    }

    /**
     * بمَ يُعرف الجدولُ ثانيةً: أسماءُ أعمدته أيّاً كان ترتيبُها وفراغاتُها.
     *
     * @param  list<string>  $headings
     */
    public static function digestOf(array $headings): string
    {
        $names = array_map(TableFile::plain(...), $headings);
        sort($names, SORT_STRING);

        return hash('sha256', implode("\x1f", $names));
    }

    /**
     * بمَ يفصل الجدولُ أيّامَه، ومعه عمودُ كلٍّ. وnull حيث لا يُقال اليومُ أجزاءً تُجمع.
     *
     * @return array<string, string>|null
     */
    public function cut(): ?array
    {
        if (! in_array($this->dataset, self::IN_PARTS, true)) return null;

        $by = array_diff_key(array_intersect_key($this->columns, array_flip(self::NATURAL[$this->dataset])), ['on_day' => true, 'currency' => true]);
        ksort($by);

        return array_map(static fn (array $told): string => (string) (((array) ($told['from'] ?? []))[0] ?? ''), $by);
    }

    /** @return list<string> الأعمدةُ التي يُقرأ منها شيء */
    public function used(): array
    {
        $used = is_array($this->key['from'] ?? null) ? $this->key['from'] : [];
        foreach ([$this->columns, ...array_column($this->children, 'columns')] as $columns) {
            foreach ($columns as $told) $used = [...$used, ...self::headingsOf($told)];
        }

        return array_values(array_unique(array_filter($used, is_string(...))));
    }

    /**
     * الأعمدةُ التي يُقرأ منها حقل.
     *
     * @param  array<string, mixed>  $told
     * @return list<mixed>
     */
    public static function headingsOf(array $told, bool $withPlus = true): array
    {
        return [...array_values((array) ($told['from'] ?? [])), ...array_values(array_filter([$withPlus ? $told['plus'] ?? null : null, $withPlus ? $told['side'] ?? null : null, $told['in'] ?? null, $told['out'] ?? null]))];
    }

    /** @return list<string> الحقولُ التي يقولها شخصٌ لكلِّ ملفّ، و`key` رقمُ المستند */
    public function asked(): array
    {
        $asked = array_keys(array_filter($this->columns, static fn (array $told): bool => ($told['asked'] ?? false) === true));

        return ($this->key['asked'] ?? false) === true ? ['key', ...$asked] : $asked;
    }

    /** @return list<string> ما يمنع القراءةَ به: كلمةٌ من مجموعة `shape` وعمّ هي */
    public function problems(): array
    {
        $dataset = Datasets::all()[$this->dataset] ?? null;
        if ($dataset === null) return ['dataset_unknown'];

        $problems = $this->problemsOf($dataset, $this->columns, '');
        foreach ($this->children as $child) {
            $its = $dataset->children[$child['dataset']] ?? null;
            $problems = [...$problems, ...($its === null ? ['dataset_unknown:' . $child['dataset']] : $this->problemsOf($its, $child['columns'], $its->key . '.'))];
        }
        if ($this->key === null && (! isset(self::NATURAL[$this->dataset]) || $this->children !== [])) $problems[] = 'field_missing:key';

        foreach ($this->used() as $heading) {
            if (! in_array($heading, $this->headings, true)) $problems[] = 'column_unknown:' . $heading;
            elseif (Unwelcome::byItsHeading($heading)) $problems[] = 'never_taken:' . $heading;
        }

        $types = $this->typesOf($dataset, $this->columns);
        foreach ($this->children as $child) if (isset($dataset->children[$child['dataset']])) $types = [...$types, ...$this->typesOf($dataset->children[$child['dataset']], $child['columns'])];

        if (array_intersect(['day', 'moment'], $types) !== [] && ! in_array($this->days, WrittenDays::ALL, true)) $problems[] = 'days_not_settled';
        if (array_intersect(['money', 'rate', 'quantity', 'decimal'], $types) !== [] && ! in_array($this->amounts, Amounts::ALL, true)) $problems[] = 'amounts_not_settled';
        if ($this->currency !== null && ! KnownCodes::exists($this->currency)) $problems[] = 'currency_unknown';
        if ($this->zone !== null && ! in_array($this->zone, DateTimeZone::listIdentifiers(), true)) $problems[] = 'zone_unknown';
        if ($this->letters !== null && ! in_array($this->letters, CharacterSet::READ, true)) $problems[] = 'letters_unknown';

        return array_values(array_unique($problems));
    }

    /**
     * @param  array<string, array<string, mixed>>  $columns
     * @return list<string>
     */
    private function problemsOf(Dataset $dataset, array $columns, string $before): array
    {
        $problems = array_map(static fn (string|int $field): string => 'field_unknown:' . $before . $field, array_keys(array_diff_key($columns, $dataset->fields)));

        foreach ($dataset->fields as $key => $field) {
            $told = $columns[$key] ?? null;
            if ($told === null) {
                // عملةٌ لا يقولها عمودٌ عملةُ الجدول أو مصدرِه
                if ($field->isRequired && $field->type !== 'currency') $problems[] = 'field_missing:' . $before . $key;

                continue;
            }

            $words = $field->type === 'one_of' ? [...array_values(is_array($told['words'] ?? null) ? $told['words'] : []), ...array_filter([$told['is'] ?? null, $told['else'] ?? null], static fn (mixed $one): bool => $one !== null)] : [];

            if (! self::isTold($told, $field, $dataset, $before)) $problems[] = 'field_told_wrongly:' . $before . $key;
            elseif (array_filter($words, static fn (mixed $one): bool => ! in_array($one, $field->words, true)) !== []) $problems[] = 'word_unknown:' . $before . $key;
            // رموزٌ بمبالغها لا سبيلَ لجدولٍ إلى قولها
            elseif ($field->type === 'map') $problems[] = 'field_not_from_a_table:' . $before . $key;
        }

        return $problems;
    }

    /** @param  array<string, mixed>  $told */
    private static function isTold(array $told, Field $field, Dataset $dataset, string $before): bool
    {
        $isHeading = static fn (mixed $one): bool => is_string($one) && $one !== '';

        return match (true) {
            isset($told['side']) && ($field->type !== 'money' || ! $isHeading($told['side']) || ! isset($told['from'])) => false,
            isset($told['plus']) && ($field->type !== 'money' || ! $isHeading($told['plus']) || ! isset($told['from'])) => false,
            array_key_exists('from', $told) => $isHeading($told['from']) || (is_array($told['from']) && $told['from'] !== [] && Arr::every($told['from'], $isHeading)),
            isset($told['in']) || isset($told['out']) => $field->type === 'money' && Arr::every(array_filter([$told['in'] ?? null, $told['out'] ?? null]), $isHeading),
            array_key_exists('is', $told) => is_scalar($told['is']) && ! in_array($field->type, ['person', 'private'], true),
            ($told['asked'] ?? false) === true => $before === '' && ! in_array($field->type, ['person', 'private'], true),
            isset($told['sum']) => $before === '' && $field->type === 'money' && is_string($told['sum']) && self::isAnAmountBelow($told['sum'], $dataset) && (! isset($told['of']) || is_string($told['of'])),
            default => false,
        };
    }

    private static function isAnAmountBelow(string $told, Dataset $dataset): bool
    {
        [$child, $field] = [...explode('.', $told, 2), ''];

        return ($dataset->children[$child]->fields[$field] ?? null)?->type === 'money';
    }

    /**
     * @param  array<string, array<string, mixed>>  $columns
     * @return list<string>
     */
    private function typesOf(Dataset $dataset, array $columns): array
    {
        $types = [];
        foreach ($columns as $key => $told) if (isset($told['from']) || isset($told['in']) || isset($told['out'])) $types[$dataset->fields[$key]->type ?? ''] = true;

        return array_keys($types);
    }
}
