<?php

namespace App\Support\Connect\Build;

use App\Models\Connect\ConnectSource;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Said;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use App\Support\Fabric\Datasets\Words as Named;
use Illuminate\Support\Arr;

/**
 * خطوةٌ كما تُكتب في صفحة: لكلِّ كلمةٍ معتادةٍ حقلُها، وما بقي من كلمات الخطوة نصٌّ تحتها. ما لا يتّسع له حقلُه يبقى في النصّ ويُقال
 * ذلك، فلا يضيع من بيانٍ شيءٌ لأنّ صفحةً لا تعرف كيف تعرضه. وما لم يمسّه أحدٌ يعود كما كان حرفاً بحرف.
 */
final class StepForm
{
    private const TEXT = 'text';

    private const NUMBER = 'number';

    private const ONE = 'one';

    private const FLAG = 'flag';

    /** سطرٌ لكلِّ قيمة */
    private const LINES = 'lines';

    /** `اسم = قيمة` في كلِّ سطر */
    private const PAIRS = 'pairs';

    /** موضعٌ في الجواب، أو قائمةٌ بـJSON حيث للقيمة نوع */
    private const VALUE = 'value';

    private const ROWS = 'rows';

    private const COLUMNS = [
        'settings' => ['key' => 'الرمز', 'names.ar' => 'اسمه بالعربية', 'names.en' => 'اسمه بالإنجليزية', 'pattern' => 'قاعدة ما يُكتب', 'one_of' => 'أو إحدى هذه (بفاصلة)', 'is' => 'أو: host أو zone أو currency', 'example' => 'مثال'],
        'auth.secrets' => ['key' => 'الرمز', 'names.ar' => 'اسمه بالعربية', 'names.en' => 'اسمه بالإنجليزية'],
    ];

    /**
     * حقولُ الخطوة بما فيها الآن، والباقي نصّاً.
     *
     * @param  array<string, mixed>  $told
     * @return array{fields: array<string, list<array<string, mixed>>>, rest: string}  الحقولُ بحسب النوع؛ و`''` لما يخصّ الموصلَ كلَّه
     */
    public static function of(array $told, string $step): array
    {
        $rest = Steps::part($told, $step);
        $fields = [];
        foreach (self::fields($told, $step) as $field) {
            $value = Arr::get($rest, $field['at']);
            $isHere = $value === null || self::fits($field['as'], $value);
            if ($isHere) $rest = self::without($rest, explode('.', $field['at']));
            $fields[$field['of']][] = $field + ['value' => $isHere ? self::shown($field['as'], $value, $field['at']) : '', 'is_elsewhere' => ! $isHere];
        }
        return ['fields' => $fields, 'rest' => $rest === [] ? '' : (string) json_encode($rest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
    }

    /**
     * ما أُرسل من الصفحة، كما يكتبه البيان.
     *
     * @param  array<string, mixed>  $told  كما كان حين فُتحت الصفحة
     * @param  array<array-key, mixed>  $typed  بموضع الحقل
     * @param  list<string>  $datasets  ما يُسأل عنه، لخطوة الأسئلة وحدَها
     * @return array<string, mixed>
     */
    public static function read(array $told, string $step, array $typed, string $rest, array $datasets = []): array
    {
        $now = self::of($told, $step);
        $part = trim($rest) === '' ? [] : (self::isText($rest, $now['rest']) ? Steps::json($now['rest']) : Steps::json($rest));
        if (! is_array($part)) throw NotBuilt::because('not_json');
        $was = Steps::part($told, $step);
        foreach (array_merge(...array_values($now['fields'])) as $field) {
            if (! array_key_exists($field['at'], $typed)) continue;
            if ($field['is_elsewhere']) continue;
            // ما لم يُمسّ هو هو، ولو كان فارغاً مكتوباً. وما كُتب في الموضعين: ما في الحقل هو الذي رآه الشخصُ بعينه
            if (self::isUntouched($typed[$field['at']], $field['value'])) $value = Arr::has($was, $field['at']) ? [Arr::get($was, $field['at'])] : [];
            else $value = array_filter([self::typed($field['as'], $typed[$field['at']], Arr::get($was, $field['at']), $field['at'])], static fn (mixed $one): bool => $one !== null);
            if ($value !== []) Arr::set($part, $field['at'], $value[0]);
        }
        if (Steps::ALL[$step]['of_a_dataset'] !== []) {
            $those = $step === Steps::QUESTIONS ? $datasets : array_keys((array) ($told['datasets'] ?? []));
            if ($step === Steps::QUESTIONS) $part['datasets'] = array_intersect_key((array) ($part['datasets'] ?? []), array_flip($those));
            // نوعٌ أُفرغت حقولُه كلُّها يُرسل فارغاً، وإلا بقي ما كان
            foreach ($those as $one) $part['datasets'][$one] ??= [];
        }

        return $part;
    }

    private static function isUntouched(mixed $typed, mixed $shown): bool
    {
        return is_array($shown) ? array_values((array) $typed) == $shown : trim(str_replace("\r\n", "\n", hub_str($typed))) === trim((string) $shown);
    }

    /**
     * @param  array<string, mixed>  $told
     * @return list<array{at: string, of: string, as: string, label: string, hint: ?string, options: array<string, string>, columns: array<string, string>, is_needed: bool}>
     */
    private static function fields(array $told, string $step): array
    {
        $own = match ($step) {
            Steps::SYSTEM => [
                ['names.ar', self::TEXT, 'الاسم بالعربية', null, true], ['names.en', self::TEXT, 'الاسم بالإنجليزية', null, true], ['area', self::ONE, 'المجال', null, true, self::said('area', ManifestCheck::AREAS)],
                ['api.version', self::TEXT, 'إصدار الواجهة', 'كما تسميه وثائقها'], ['api.read_on', self::TEXT, 'يوم قُرئت وثائقها', 'مثل 2027-01-26', true], ['api.documents', self::PAIRS, 'صفحات الوثائق', 'في كل سطر: اسم = https://…', true],
            ],
            Steps::HOST => [
                ['hosts', self::LINES, 'الخوادم التي تُسأل', 'الاسم الدقيق وحده، في كل سطر خادم: api.example.com. وخادم يُكتب لكل حساب: {own:shop}', true],
                ['settings', self::ROWS, 'ما يُكتب لكل حساب', 'رقم المتجر مثلاً. القاعدة تشمل النص كله: /^[0-9]{4,12}$/. والأسرار في «طريقة الدخول» لا هنا.'],
            ],
            Steps::SIGN_IN => [
                ['auth.kind', self::ONE, 'نوع الدخول', null, true, ['bearer' => 'مفتاح في Authorization: Bearer', 'header' => 'مفتاح في ترويسة باسمها', 'query' => 'مفتاح في العنوان', 'basic' => 'اسم وكلمة مرور', 'refresh' => 'حق يُجدَّد', 'client' => 'حق لتطبيق', 'signed' => 'طلب موقَّع', 'none' => 'بلا دخول']],
                ['auth.name', self::TEXT, 'اسم الترويسة أو الكلمة', 'حيث المفتاح في ترويسة أو في العنوان'], ['auth.before', self::TEXT, 'ما يسبق المفتاح', null],
                ['auth.secrets', self::ROWS, 'الأسرار المطلوبة', 'أسماؤها لا قيمها. تُعطى القيمة لكل حساب وحده، وتُحفظ في الخزنة.'],
                ['auth.reads', self::LINES, 'الصلاحيات التي يلزمها', 'صلاحيات القراءة فقط، في كل سطر واحدة'], ['auth.how.ar', self::TEXT, 'من أين يأتي المفتاح (بالعربية)', null], ['auth.how.en', self::TEXT, 'من أين يأتي المفتاح (بالإنجليزية)', null],
            ],
            Steps::ACCOUNT => [
                ['probe.path', self::TEXT, 'سؤال صغير يثبت الصلاحية', 'مثل /v1/me', true], ['probe.must', self::LINES, 'ما يجب أن يوجد في جوابه', null, true], ['probe.name', self::TEXT, 'أين اسم الحساب في جوابه', null],
                ['sources.kind', self::ONE, 'ماذا في الحساب', null, true, self::said('kind', ConnectSource::KINDS)], ['sources.one.key', self::TEXT, 'أين رقمه', null], ['sources.one.name', self::TEXT, 'أين اسمه', null],
                ['sources.one.currency', self::TEXT, 'أين عملته', null], ['sources.one.zone', self::TEXT, 'أين منطقته الزمنية', null],
            ],
            Steps::RHYTHM => [['limits.every_ms', self::NUMBER, 'المهلة بين سؤالين، بأجزاء الألف من الثانية', null], ['limits.again_after', self::TEXT, 'الترويسة التي تقول متى يُسأل ثانية', 'مثل Retry-After'], ['limits.a_day', self::NUMBER, 'أكثر الأسئلة في اليوم', null]],
            default => [],
        };
        $all = array_map(static fn (array $one): array => self::field('', $one[0], $one), $own);
        foreach (array_keys((array) ($told['datasets'] ?? [])) as $dataset) {
            if (! isset(Datasets::all()[$dataset])) continue;
            foreach (self::ofADataset($step, (string) $dataset) as $one) $all[] = self::field((string) $dataset, "datasets.{$dataset}.{$one[0]}", $one);
        }

        return $all;
    }

    /** @return list<array<int, mixed>> */
    private static function ofADataset(string $step, string $dataset): array
    {
        return match ($step) {
            Steps::QUESTIONS => [
                ['ask.path', self::TEXT, 'العنوان', 'مثل /v1/orders', true], ['ask.method', self::ONE, 'الطريقة', 'POST لا تُقبل إلا بما يثبت أنها تقرأ', false, ['GET' => 'GET', 'POST' => 'POST']],
                ['ask.query', self::PAIRS, 'ما يُطلب في العنوان', 'في كل سطر: اسم = قيمة. ويُملأ: {since} {cursor} {page} {offset} {size} {day}'], ['ask.size', self::NUMBER, 'عدد السجلات في الصفحة', null],
                ['ask.reading', self::VALUE, 'ما يثبت أن POST تقرأ فقط', 'بـJSON: لماذا، وعنوان الوثائق التي تقوله'], ['ask.body', self::VALUE, 'ما يُرسل مع POST', 'بـJSON'],
                ['rows', self::TEXT, 'أين السجلات في الجواب', 'مثل data.orders'], ['one_row', self::FLAG, 'الجواب سجل واحد', null], ['must', self::LINES, 'ما يجب أن يوجد في الجواب', null],
            ],
            Steps::PAGES => [
                ['pages.kind', self::ONE, 'كيف تُطلب الصفحة التالية', null, true, ['none' => 'لا صفحات أخرى', 'number' => 'برقم الصفحة', 'offset' => 'بعدد ما سبق', 'cursor' => 'بعلامة في الجواب', 'link' => 'برابط في الترويسة', 'address' => 'بعنوان في الجواب', 'days' => 'يوماً يوماً']],
                ['pages.param', self::TEXT, 'اسمها في السؤال', null], ['pages.from', self::NUMBER, 'تبدأ من', null], ['pages.next', self::TEXT, 'أين العلامة التالية في الجواب', null], ['pages.more', self::TEXT, 'أين يقول إن هناك المزيد', null],
                ['pages.of', self::TEXT, 'أين العدد الكلي', null], ['pages.of_is', self::ONE, 'العدد الكلي هو', null, false, ['rows' => 'عدد السجلات', 'pages' => 'عدد الصفحات']], ['pages.words', self::LINES, 'الكلمات المسموحة في العنوان التالي', null],
                ['pages.sorted_by', self::VALUE, 'الوقت الذي تُرتَّب به', null],
            ],
            Steps::FIELDS => self::places($dataset),
            Steps::CHANGES => [
                ['by.kind', self::ONE, 'كيف يُعرف الجديد', null, true, ['changed' => 'بوقت آخر تغيير', 'day' => 'باليوم', 'cursor' => 'بعلامة يحفظها', 'numbers' => 'بأرقام نعرفها', 'none' => 'يُقرأ كل شيء كل مرة']],
                ['by.as', self::TEXT, 'كيف يُكتب الوقت في السؤال', 'مثل iso أو unix'], ['by.overlap_minutes', self::NUMBER, 'كم دقيقة يُعاد من قبلها', null], ['days.back', self::NUMBER, 'كم يوماً إلى الوراء يعطي', null], ['whole', self::FLAG, 'الجواب كل ما هو قائم: ما غاب عنه زال', null],
            ],
            Steps::RHYTHM => [['every_minutes.usual', self::NUMBER, 'يُقرأ كل كذا دقيقة', null], ['every_minutes.least', self::NUMBER, 'وأسرع ما يجوز', null]],
            default => [],
        };
    }

    /** أين كلُّ حقلٍ من السجلّ. ما لا بدّ منه أوّلاً @return list<array<int, mixed>> */
    private static function places(string $dataset): array
    {
        $set = Datasets::get($dataset);
        $fields = array_map(static fn (Field $one): array => ["map.{$one->key}", self::VALUE, Named::field($one->key), self::howRead($one), $one->isRequired], array_values($set->fields));
        usort($fields, static fn (array $a, array $b): int => $b[4] <=> $a[4]);

        return [['map.key', self::VALUE, Named::field('key'), 'ما يبقى ثابتاً للسجل الواحد', true], ['map.seen_at', self::VALUE, Named::field('seen_at'), null], ...$fields, ['map.is_gone', self::VALUE, Named::field('is_gone'), null]];
    }

    private static function howRead(Field $one): ?string
    {
        return match ($one->type) {
            'money' => 'مبلغ: ["total", "money"]، أو "money:minor" إن كان بأجزاء المئة',
            'one_of' => 'بكلماتنا: ["state", "one_of" …] في المزيد، وهي: '.implode('، ', array_slice($one->words, 0, 12)),
            'day' => 'يوم', 'moment' => 'وقت', 'person' => 'شخص: يُحفظ رمزاً لا اسماً',
            default => null,
        };
    }

    /**
     * @param  array<int, mixed>  $one
     * @return array{at: string, of: string, as: string, label: string, hint: ?string, options: array<string, string>, columns: array<string, string>, is_needed: bool}
     */
    private static function field(string $of, string $at, array $one): array
    {
        return ['at' => $at, 'of' => $of, 'as' => $one[1], 'label' => $one[2], 'hint' => $one[3] ?? null, 'options' => $one[5] ?? [], 'columns' => self::COLUMNS[$at] ?? [], 'is_needed' => (bool) ($one[4] ?? false)];
    }

    /** @param  list<string>  $codes  @return array<string, string> */
    private static function said(string $group, array $codes): array
    {
        return array_combine($codes, array_map(static fn (string $one): string => Said::of($group, $one), $codes));
    }

    private static function fits(string $as, mixed $value): bool
    {
        return match ($as) {
            self::TEXT, self::ONE => is_string($value), self::NUMBER => is_int($value), self::FLAG => is_bool($value),
            self::LINES => is_array($value) && array_is_list($value) && Arr::every($value, static fn (mixed $one): bool => is_string($one) && ! str_contains($one, "\n")),
            self::PAIRS => is_array($value) && ($value === [] || ! array_is_list($value)) && Arr::every($value, static fn (mixed $one, int|string $name): bool => is_scalar($one) && ! is_bool($one) && ! is_float($one) && ! str_contains($name.$one, "\n") && ! str_contains((string) $name, '=')),
            self::ROWS => is_array($value) && array_is_list($value) && Arr::every($value, static fn (mixed $one): bool => is_array($one)),
            default => true,
        };
    }

    /** @return string|list<array<string, string>> */
    private static function shown(string $as, mixed $value, string $at): string|array
    {
        if ($as === self::ROWS) {
            return array_map(static fn (array $row): array => array_map(static fn (string $column): string => self::cell(Arr::get($row, $column)), array_combine(array_keys(self::COLUMNS[$at]), array_keys(self::COLUMNS[$at]))), (array) $value);
        }
        if ($value === null) return '';

        return match ($as) {
            self::FLAG => $value ? '1' : '0', self::LINES => implode("\n", $value),
            self::PAIRS => implode("\n", array_map(static fn (int|string $name, mixed $one): string => "{$name} = {$one}", array_keys($value), $value)),
            self::VALUE => is_string($value) && ! self::looksLikeJson($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            default => (string) $value,
        };
    }

    private static function cell(mixed $one): string
    {
        return match (true) {
            is_array($one) && array_is_list($one) => implode(', ', array_filter($one, is_string(...))), is_scalar($one) => (string) $one, default => ''
        };
    }

    /** ما كُتب في حقل، أو null حيث لم يُكتب شيء */
    private static function typed(string $as, mixed $typed, mixed $was, string $at): mixed
    {
        if ($as === self::ROWS) return self::typedRows((array) $typed, (array) $was, $at);
        $typed = trim(str_replace("\r\n", "\n", hub_str($typed)));
        if ($typed === '') return null;
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $typed)), static fn (string $one): bool => $one !== ''));

        return match ($as) {
            self::NUMBER => preg_match('/^\d{1,9}$/D', $typed) === 1 ? (int) $typed : throw NotBuilt::because("not_a_number:{$at}"),
            self::FLAG => $typed === '1' ? true : null,
            self::LINES => $lines,
            self::PAIRS => self::typedPairs($lines, $at),
            self::VALUE => self::looksLikeJson($typed) ? Steps::json($typed) : $typed,
            default => $typed,
        };
    }

    /** @param  list<string>  $lines  @return array<string, string> */
    private static function typedPairs(array $lines, string $at): array
    {
        $pairs = [];
        foreach ($lines as $line) {
            if (! str_contains($line, '=')) throw NotBuilt::because("not_a_pair:{$at}");
            [$name, $value] = explode('=', $line, 2);
            $pairs[trim($name)] = trim($value);
        }

        return $pairs;
    }

    /**
     * صفٌّ بلا رمزٍ يُحذف. وما في الصفّ ولا عمودَ له (شرحُه مثلاً) يبقى معه برمزه.
     *
     * @param  array<array-key, mixed>  $typed
     * @param  array<array-key, mixed>  $was
     * @return list<array<string, mixed>>|null
     */
    private static function typedRows(array $typed, array $was, string $at): ?array
    {
        $before = array_column(array_filter($was, is_array(...)), null, 'key');
        $rows = [];
        foreach ($typed as $one) {
            $one = array_map(static fn (mixed $its): string => trim(hub_str($its)), (array) $one);
            if (($one['key'] ?? '') === '') continue;
            $row = $before[$one['key']] ?? [];
            foreach (array_keys(self::COLUMNS[$at]) as $column) {
                if (! isset($one[$column]) || $one[$column] === self::cell(Arr::get($row, $column))) continue;
                if ($one[$column] === '') Arr::forget($row, $column);
                else Arr::set($row, $column, $column === 'one_of' ? array_values(array_filter(array_map(trim(...), explode(',', $one[$column])), static fn (string $its): bool => $its !== '')) : $one[$column]);
            }
            $rows[] = $row;
        }

        return $rows === [] ? null : $rows;
    }

    private static function looksLikeJson(string $text): bool
    {
        return preg_match('/^\s*[\[{"]/', $text) === 1;
    }

    private static function isText(string $one, string $other): bool
    {
        return trim(str_replace("\r\n", "\n", $one)) === trim($other);
    }

    /** بلا هذا الموضع. وغلافٌ لم يبقَ فيه شيءٌ يذهب معه @param array<array-key, mixed> $one @param list<string> $way @return array<array-key, mixed> */
    private static function without(array $one, array $way): array
    {
        $name = array_shift($way);
        if ($name === null || ! array_key_exists($name, $one)) return $one;
        $left = $way === [] || ! is_array($one[$name]) ? null : self::without($one[$name], $way);
        if ($left === null && $way !== []) return $one;
        if ($left === null || $left === [] && $one[$name] !== []) unset($one[$name]);
        else $one[$name] = $left;

        return $one;
    }
}
