<?php

namespace App\Support\Connect\Reading;

use App\Support\Connect\Contracts\NamesAPerson;
use App\Support\Connect\Manifest\FieldTold;
use App\Support\Connect\Manifest\ManifestCheck;
use App\Support\Connect\Manifest\Place;
use App\Support\Connect\Manifest\Reads;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Field;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;

/**
 * يصنع صفوفَ الحقائق ممّا قاله مزوّد. وما لا يُقرأ يُنحّى برقمه والحقلِ ونوعِ ما وقف هناك، لا القيمة، ويمضي غيرُه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Rows.php
 */
final class Rows
{
    /** @var array<string, FieldTold> */
    private array $fields;

    /** @var array<string, array{rows: Place, keep: array<string, list<mixed>>, fields: array<string, FieldTold>}> */
    private array $children = [];

    private readonly Words $words;

    /** @var array<string, int> كم صفّاً كان له موضعُ حقل */
    private array $had = [];

    /** @var array<string, int> كم صفّاً كان ينبغي أن يكون له */
    private array $of = [];

    public function __construct(private readonly Reads $reads, NamesAPerson $persons, string $company, private readonly ?string $currency, string $zone, private readonly ?string $source = null)
    {
        $dataset = $reads->dataset();
        $this->fields = self::told($dataset, $reads->map);
        $this->words = new Words($persons, $company, $reads->zone === 'source' ? $zone : $reads->zone, $reads->decimal, $reads->thousands);

        foreach ($reads->with as $child => $one) {
            $this->children[$child] = isset($one['each'])
                ? ['each' => array_map(static fn (array $map): array => self::told($dataset->children[$child], $map), array_values($one['each']))]
                : ['rows' => Place::read($one['rows']), 'keep' => (array) ($one['keep_if'] ?? []), 'fields' => self::told($dataset->children[$child], $one['map'])];
        }
    }

    /**
     * @param  array<string, mixed>  $map
     * @return array<string, FieldTold> العملاتُ أوّلاً، لأنّ المبالغَ تستند إليها
     */
    private static function told(Dataset $dataset, array $map): array
    {
        $told = [];

        foreach ($map as $key => $one) {
            $field = $dataset->fields[$key] ?? Field::read($key, ['key' => 'key', 'seen_at' => 'moment', 'is_gone' => 'flag'][$key]);
            $told[$key] = FieldTold::read($field, $one);
        }

        uasort($told, static fn (FieldTold $a, FieldTold $b): int => ($b->field->type === 'currency') <=> ($a->field->type === 'currency'));

        return $told;
    }

    /**
     * هل يؤخذ الصفُّ أصلاً.
     *
     * @param  list<mixed>  $around
     */
    public function isWanted(mixed $raw, array $around, mixed $whole): bool
    {
        foreach (array_keys($this->reads->keepIf) as $place) {
            $this->had('keep_if.'.$place, Place::read($place)->in($raw, $around, $whole)[0]);
        }

        // `{currency}` عملةُ المصدر: ما يخصّ الحسابَ كلَّه ويُقال بعملة أحد متاجره.
        $keep = array_map(fn (array $values): array => array_map(fn (mixed $one): mixed => $one === '{currency}' ? (string) $this->currency : $one, $values), $this->reads->keepIf);

        return self::kept($keep, $raw, $around, $whole);
    }

    /**
     * @param  list<array{0: mixed, 1: list<mixed>}>  $raws
     * @return array{rows: list<Row>, refused: list<array{key: ?string, why: string, field: ?string, given: ?string}>}
     */
    public function of(array $raws, mixed $whole): array
    {
        [$rows, $refused] = [[], []];

        foreach ($raws as $nth => [$raw, $around]) {
            $key = null;

            try {
                if (! is_array($raw)) {
                    throw new Unread('not_a_row');
                }

                $key = $this->key($raw, $around, $whole, $nth) ?? throw new Unread('key_missing', 'key');
                $rows[] = $this->row($key, $raw, $around, $whole, $nth);
            } catch (Unread $unread) {
                $refused[] = ['key' => $key, 'why' => $unread->why, 'field' => $unread->field, 'given' => $unread->field === null ? get_debug_type($raw) : $this->kindOf($unread->field, $raw, $around, $whole)];
            }
        }

        return ['rows' => $rows, 'refused' => $refused];
    }

    /** @param  list<mixed>  $around */
    public function key(mixed $raw, array $around, mixed $whole, int $nth = 0): ?string
    {
        $key = $this->value($this->fields['key'], $raw, $around, $whole, $nth, null);

        return is_string($key) && mb_strlen($key) <= LongKey::MOST ? $key : null;
    }

    /**
     * كذلك، وما لا يُقرأ كأنّه لا يوجد.
     *
     * @param  list<mixed>  $around
     */
    public function keyOrNone(mixed $raw, array $around, mixed $whole, int $nth = 0): ?string
    {
        try {
            return $this->key($raw, $around, $whole, $nth);
        } catch (Unread) {
            return null;
        }
    }

    /**
     * من أين إلى أين تبلغ صفحةٌ في قائمةٍ مرتّبةٍ بلحظة: لحظةُ أوّلها، والثانيةُ التي قبل آخرها، ومنها فصاعداً لم يُرَ شيءٌ
     * كاملاً. null حيث الصفحةُ ليست بهذا الترتيب.
     *
     * @param  list<array{0: mixed, 1: list<mixed>}>  $raws
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}|null
     */
    public function reaches(array $raws, mixed $whole): ?array
    {
        $told = FieldTold::read(Field::read('sorted_by', 'moment'), $this->reads->pages['sorted_by']);
        [$first, $last] = [null, null];

        foreach ($raws as [$raw, $around]) {
            try {
                $at = $this->value($told, $raw, $around, $whole, 0, null);
            } catch (Unread) {
                return null;
            }

            if (! $at instanceof CarbonImmutable || ($last !== null && $at->lessThan($last))) {
                return null;
            }

            [$first, $last] = [$first ?? $at, $at];
        }

        return $first === null || $last === null ? null : [$first, $last->startOfSecond()->subSecond()];
    }

    /** @return array<string, int> */
    public function unknownWords(): array
    {
        return $this->words->unknown();
    }

    /** يكتب أنّ صفّاً بُحث فيه عن شيء، وهل كان. */
    private function had(string $what, bool $isThere): bool
    {
        $this->of[$what] = ($this->of[$what] ?? 0) + 1;
        $this->had[$what] = ($this->had[$what] ?? 0) + ($isThere ? 1 : 0);

        return $isThere;
    }

    /** @return list<string> حقولُ البيان وقوائمُ الصفّ التي لم يحمل موضعَها صفّ */
    public function missing(): array
    {
        return array_values(array_filter(array_keys($this->of), fn (string $field): bool => ($this->had[$field] ?? 0) === 0));
    }

    /** @param  list<mixed>  $around */
    private function row(string $key, mixed $raw, array $around, mixed $whole, int $nth): Row
    {
        $ofGone = array_intersect_key($this->fields, array_flip(ManifestCheck::OF_EVERY_ROW));
        // ما ذهب لا يُحسب منه شيءٌ آخر، فلا يمنع شيءٌ أن يُقال إنّه ذهب.
        $isGone = isset($ofGone['is_gone']) && ($this->values(['is_gone' => $ofGone['is_gone']], '', $raw, $around, $whole, $nth, [])['is_gone'] ?? false) === true;
        $values = $this->values($isGone ? $ofGone : $this->fields, '', $raw, $around, $whole, $nth, []);
        $children = [];

        foreach ($isGone ? [] : $this->children as $child => $told) {
            if (isset($told['each'])) {
                $children[$child] = $this->sideBySide($child, $told['each'], $raw, $around, $whole, $values);

                continue;
            }

            $below = $told['rows']->isOfTheWhole || $told['rows']->up > 0 ? null : $told['rows']->rowsIn($raw);

            if (! $this->had($child, $below !== null)) {
                continue;
            }

            $children[$child] = [];
            $nthOne = 0;

            foreach ($below as [$one, $above]) {
                if (self::kept($told['keep'], $one, [...$above, $raw], $whole)) {
                    $children[$child][] = $this->values($told['fields'], $child.'.', $one, [...$above, ...$around], $whole, ++$nthOne, $values);
                }
            }
        }

        $seenAt = $values['seen_at'] ?? null;

        foreach ($isGone ? [] : $this->reads->dataset()->required() as $field) {
            if (($values[$field] ?? null) === null && $this->reads->dataset()->fields[$field]->type !== 'currency') {
                throw new Unread('field_missing', $field);
            }
        }

        return new Row($key, $seenAt instanceof CarbonImmutable ? $seenAt : null, array_diff_key($values, array_flip(ManifestCheck::OF_EVERY_ROW)), $children, $isGone);
    }

    /**
     * صفوفُ تابعٍ تُقال جنباً إلى جنبٍ في أعمدة صفٍّ واحد. وما لم يُقل فيه شيءٌ ليس صفّاً.
     *
     * @param  list<array<string, FieldTold>>  $each
     * @param  list<mixed>  $around
     * @param  array<string, mixed>  $above
     * @return list<array<string, mixed>>
     */
    private function sideBySide(string $child, array $each, mixed $raw, array $around, mixed $whole, array $above): array
    {
        $rows = [];

        foreach ($each as $fields) {
            $isTold = false;

            foreach ($fields as $field) {
                foreach ($field->places() as $place) {
                    $read = Place::read($place);
                    [$isThere, $value] = $read->in($raw, $around, $whole);
                    $isTold = $isTold || ($value !== null && $value !== '' && $value !== []);
                    // ما يُبحث عنه بكلمته في قائمةٍ يغيب أيّاماً كثيرةً ولا يقول شيئاً عن الشكل.
                    $read->looksForAWord() || $this->had($child.'.'.$place, $isThere);
                }
            }

            if ($isTold) {
                $rows[] = $this->values($fields, null, $raw, $around, $whole, count($rows) + 1, $above);
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, FieldTold>  $fields
     * @param  ?string  $of  ما يُقال الحقلُ الغائبُ تحته، أو null حيث قيل من قبل
     * @param  list<mixed>  $around
     * @param  array<string, mixed>  $above  حقولُ ما يتبعه
     * @return array<string, mixed> حقلٌ لم يُقل ليس فيها، وحقلٌ قيل فارغاً قيمتُه null
     */
    private function values(array $fields, ?string $of, mixed $raw, array $around, mixed $whole, int $nth, array $above): array
    {
        $values = [];

        foreach ($fields as $key => $told) {
            $places = $told->places();

            if ($places !== []) {
                $isThere = static fn (string $place): bool => Place::read($place)->in($raw, $around, $whole)[0];

                $stands = $told->needsEveryPlace() ? Arr::every($places, $isThere) : Arr::some($places, $isThere);

                if ($of === null ? ! $stands : ! $this->had($of.$key, $stands)) {
                    continue;
                }
            }

            $in = $told->currencyField;
            // عملةُ المصدر تُقصد حيث يقول البيانُ ذلك أو لا يسأل عن عملة. وما له موضعٌ ولم يُقل فيه فهو مجهول.
            $currency = $values[$in] ?? $above[$in] ?? (isset($fields[$in]) || isset($this->fields[$in]) ? null : $this->currency);

            try {
                $values[$key] = $this->value($told, $raw, $around, $whole, $nth, is_string($currency) ? $currency : null);
            } catch (Unread $unread) {
                throw new Unread($unread->why, $unread->why === 'currency_unknown' ? $of.$in : $of.$key);
            }

            if ($currency === null && isset($values[$key]) && ($told->field->type === 'money' || $told->as === 'money')) {
                throw new Unread('currency_unknown', $of.$in);
            }
        }

        return $values;
    }

    /** @param  list<mixed>  $around */
    private function value(FieldTold $told, mixed $raw, array $around, mixed $whole, int $nth, ?string $currency): mixed
    {
        $at = static fn (string $place): mixed => Place::read($place)->in($raw, $around, $whole)[1];

        if ($told->from === 'list_of') {
            return ($given = $at($told->what)) === null ? null : $this->words->listed($given);
        }

        if ($told->from === 'map_of') {
            return ($given = $at(is_array($told->what) ? $told->what[0] : $told->what)) === null ? null : $this->words->mapped($told, $given, $currency);
        }

        return $this->words->read($told, match ($told->from) {
            FieldTold::PLACE => $at($told->what),
            FieldTold::SOURCE => $this->currency,
            FieldTold::NTH => (string) $nth,
            'source_key' => $this->source,
            'is' => $told->what,
            'any_of' => Arr::some($told->what, static fn (string $place): bool => ! in_array($at($place), [null, false, 'false', '', 0, '0', []], true)),
            'first_of' => Arr::first(array_map($at, $told->what), static fn (mixed $one): bool => $one !== null && $one !== ''),
            'sum_of' => self::parts($told->what, $raw, $around, $whole),
            default => array_map($at, $told->what),
        }, $currency);
    }

    /**
     * ممَّ يُصنع مجموع: مبلغُ موضع، أو كلُّها حيث يدخل قائمة. قائمةٌ بلا شيءٍ لا تزيد شيئاً، وشيءٌ بلا مبلغه يترك المجموعَ
     * مجهولاً.
     *
     * @param  list<string>  $places
     * @param  list<mixed>  $around
     * @return list<mixed>
     */
    private static function parts(array $places, mixed $raw, array $around, mixed $whole): array
    {
        $parts = [];

        foreach ($places as $written) {
            $place = Place::read(FieldTold::unsigned($written));
            $found = $place->findsSeveral() ? $place->inEach($raw, $around, $whole) ?? [null] : [$place->in($raw, $around, $whole)[1]];
            $parts = [...$parts, ...($written[0] === '-' ? array_map(self::turned(...), $found) : $found)];
        }

        return $parts;
    }

    private static function turned(mixed $amount): mixed
    {
        return match (true) {
            is_int($amount), is_float($amount) => -$amount,
            is_string($amount) && $amount !== '' => str_starts_with($amount, '-') ? substr($amount, 1) : '-'.$amount,
            default => $amount,
        };
    }

    /**
     * @param  array<string, list<mixed>|array{not: list<mixed>}>  $keep  القيمُ التي تؤخذ، أو التي تُترك
     * @param  list<mixed>  $around
     */
    private static function kept(array $keep, mixed $raw, array $around, mixed $whole): bool
    {
        foreach ($keep as $place => $values) {
            [$is, $value] = Place::read($place)->in($raw, $around, $whole);

            $isWithout = array_key_exists('not', $values);

            // بلا الموضع لا يستطيع أحدٌ أن يقول في أيِّ جانبٍ هو. إن أُخذ نُحّي أو قيل إنّه غائب؛ وإن تُرك ذهب بلا كلمة.
            if ($is && in_array(FieldTold::plain(is_scalar($value) ? $value : ''), array_map(FieldTold::plain(...), $isWithout ? $values['not'] : $values), true) === $isWithout) {
                return false;
            }
        }

        return true;
    }

    /** @param  list<mixed>  $around */
    private function kindOf(string $field, mixed $raw, array $around, mixed $whole): ?string
    {
        $place = ($this->fields[$field] ?? null)?->place();

        return $place === null ? null : get_debug_type(Place::read($place)->in($raw, $around, $whole)[1]);
    }
}
