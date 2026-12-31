<?php

namespace App\Support\Connect\Files\Shapes;

use App\Support\Connect\Files\Found;
use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Table;
use App\Support\Connect\Files\TableFile;
use App\Support\Connect\Files\Unwelcome;
use App\Support\Connect\Files\Written\Amounts;
use App\Support\Connect\Files\Written\Digits;
use App\Support\Connect\Files\Written\WrittenDays;
use App\Support\Connect\Reading\LongKey;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Field;
use App\Support\Fabric\Intake\Intake;
use App\Support\Fabric\Intake\Persons;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Arr;

/**
 * أسطرُ جدولٍ تصير صفوفَ نوعٍ بشكله.
 *
 * سطرٌ لا يُقرأ يُقال بسببه ولا يوقف غيرَه. وحيث تنتمي أسطرٌ إلى شيءٍ واحد (طلبٍ أو تحويل) تُجمع برقمه، وواحدٌ منها لا يُقرأ
 * يوقف الشيءَ كلَّه: نصفُ تسويةٍ ليس تسوية.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Shapes/Shaper.php
 */
final class Shaper
{
    /** كم سطراً يُمسك معاً حيث تنتمي بعضُها إلى بعض */
    public const MOST_TOGETHER = 50_000;

    /** ما يسمّي تابعاً لا رقمَ له، بهذا الترتيب دائماً: ترتيبُ الأعمدة المحفوظة قد يتبدّل */
    private const NAMES_A_PART = ['kind', 'for_key', 'sku', 'product_key', 'action'];

    private readonly Dataset $dataset;

    /** @var array<string, int|true> ما لُقي من قبل */
    private array $met = [];

    /** @var array<string, array<string, string>> بالتابع والحقل، كلماتُ الجدول كما تُقارن => كلمتُنا */
    private array $words = [];

    /** @var array<string, array<string, list<mixed>>> العناوينُ التي يُقرأ منها كلُّ حقل */
    private array $headings = [];

    /** @var array<string, array{0: mixed, 1: ?string}> ما يقوله الشكلُ نفسُه عن كلِّ سطر */
    private array $fixed = [];

    /** عملةُ ما تنتمي إليه الأجزاء، لما لا مكانَ فيه لعملةٍ خاصّة */
    private ?string $above = null;

    /**
     * @param  array<string, string>  $given  ما قاله شخصٌ لهذا الملفّ، بالحقل
     * @param  ?string  $currency  عملةُ المصدر، حيث لا يقولها عمودٌ ولا الشكل
     * @param  ?CarbonImmutable  $madeAt  اللحظةُ التي يصحّ فيها الجدولُ حيث تُعرف
     * @param  bool  $isBack  السالبُ في عمود الخارج رُدّ ولم يخرج ({@see Sides::isBack()})
     */
    public function __construct(private readonly Shape $shape, private readonly Cells $cells, private readonly array $given = [], private readonly ?string $currency = null, private readonly ?CarbonImmutable $madeAt = null, private readonly bool $isBack = false)
    {
        $this->dataset = Datasets::get($shape->dataset);
    }

    /**
     * @param  iterable<int, array<string, string>>  $lines
     * @return Generator<int, Found>
     */
    public function rows(iterable $lines): Generator
    {
        if ($this->shape->children !== []) {
            yield from $this->together($lines);

            return;
        }

        foreach ($lines as $line => $cells) {
            try {
                self::isWhole($cells);
                $values = $this->values($this->dataset, $this->shape->columns, $cells, '');
                [$key, $otherwise] = $this->keyOf($values, $cells);

                yield Found::row($this->dataset->key, $line, new Row($key, $this->madeAt, $values + $this->empties('', $this->shape->columns, $cells)), $otherwise);
            } catch (Unreadable $why) {
                yield Found::unread($this->dataset->key, $line, $why->why, $why->field);
            }
        }
    }

    /**
     * @param  iterable<int, array<string, string>>  $lines
     * @return Generator<int, Found>
     */
    private function together(iterable $lines): Generator
    {
        /** @var array<string, array{line: int, values: array<string, mixed>, empty: array<string, null>, children: array<string, list<array<string, mixed>>>, isBroken: bool}> $whole */
        $whole = [];
        $held = 0;
        // الجمعُ يُحسب بعد الأسطر كلِّها، فلا يُقرأ من سطر
        $columns = array_filter($this->shape->columns, static fn (array $told): bool => ! isset($told['sum']));

        foreach ($lines as $line => $cells) {
            $key = null;

            try {
                $key = (string) $this->numberOf($cells);
                $whole[$key] ??= ['line' => $line, 'values' => [], 'empty' => [], 'children' => [], 'isBroken' => false];
                self::isWhole($cells);

                foreach ($this->values($this->dataset, $columns, $cells, '', mayMiss: true) as $field => $value) {
                    // ما يخصّ المستندَ كلَّه يقف على سطره الأوّل، أو على كلِّ سطرٍ هو نفسُه
                    if (($whole[$key]['values'][$field] ?? $value) !== $value) throw new Unreadable('lines_differ', $field);
                    $whole[$key]['values'][$field] = $value;
                }
                $whole[$key]['empty'] += $this->empties('', $this->shape->columns, $cells);
                $this->above = $whole[$key]['values']['currency'] ?? $this->shape->currency ?? $this->currency;

                foreach ($this->shape->children as $at => $child) {
                    if ($this->isATotal($child, $cells, $whole[$key]['children'][$child['dataset']] ?? [])) break;

                    $its = $this->childOf($child, $cells, $at);
                    if ($its === null) continue;
                    $before = $this->met["{$key}/{$at}/{$its['key']}"] = (int) ($this->met["{$key}/{$at}/{$its['key']}"] ?? 0) + 1;
                    $whole[$key]['children'][$child['dataset']][] = [...$its, 'key' => MadeKey::placed($its['key'], $before)];
                    $held++;
                }
            } catch (Unreadable $why) {
                yield Found::unread($this->dataset->key, $line, $why->why, $why->field);

                if ($key !== null) $whole[$key]['isBroken'] = true;
            }

            if ($held > self::MOST_TOGETHER) {
                yield Found::unread($this->dataset->key, $line, 'too_much_belongs_together');

                return;
            }
        }

        foreach ($whole as $key => $one) {
            try {
                if ($one['isBroken']) throw new Unreadable('a_line_of_it_is_unreadable');

                $values = $this->sums($one['values'], $one['children']);
                foreach ($this->dataset->required() as $field) if (! isset($values[$field])) throw new Unreadable('nothing_there', $field);

                yield Found::row($this->dataset->key, $one['line'], new Row((string) $key, null, $values + $one['empty'], $one['children']));
            } catch (Unreadable $why) {
                yield Found::unread($this->dataset->key, $one['line'], $why->why, $why->field);
            }
        }
    }

    /**
     * حيث يقول عمودٌ ما كلُّ سطر، فالسطرُ الذي لا يقول ذلك ولا عمّن هو يجمع ما فوقه. وعليه أن يطابقه: مجموعٌ لا يطابق سطرٌ ناقص.
     *
     * @param  array{dataset: string, columns: array<string, array<string, mixed>>}  $child
     * @param  array<string, string>  $cells
     * @param  list<array<string, mixed>>  $above
     */
    private function isATotal(array $child, array $cells, array $above): bool
    {
        $columns = $child['columns'];
        if (! isset($columns['kind']['from']) || $this->said($columns['kind'], $cells) !== '' || Arr::some(['for_key', 'order_number'], fn (string $name): bool => $this->said($columns[$name] ?? [], $cells) !== '')) return false;

        $of = isset($columns['net']['from']) ? 'net' : 'amount';
        if ($this->said($columns[$of] ?? [], $cells) === '') return false;

        [$told] = $this->value($this->dataset->children[$child['dataset']]->fields[$of], array_diff_key($columns[$of], ['plus' => true]), $cells, $child['dataset'] . '.');
        $sum = array_reduce($above, static fn (BigDecimal $sum, array $one): BigDecimal => $sum->plus($one[$of] ?? 0), BigDecimal::zero());

        return $above !== [] && $sum->isEqualTo((string) $told) ? true : throw new Unreadable('total_does_not_fit', $child['dataset'] . '.' . $of);
    }

    /**
     * @param  array{dataset: string, columns: array<string, array<string, mixed>>}  $child
     * @param  array<string, string>  $cells
     * @return ?array<string, mixed> null حيث لا شيءَ منه في هذا السطر
     */
    private function childOf(array $child, array $cells, int $at): ?array
    {
        $dataset = $this->dataset->children[$child['dataset']];
        $says = Arr::some($child['columns'], fn (array $told): bool => isset($told['from']) && $this->said($told, $cells) !== '' && ($told['names'] ?? false) !== true);

        // كلفةٌ لها عمودٌ وليست في هذا السطر لا شيء. وصفرٌ كُتب هناك شيء
        if (! $says || $this->isMissing($dataset, $child['columns'], $cells)) return null;

        $values = $this->values($dataset, $child['columns'], $cells, $child['dataset'] . '.');

        // رسمٌ كُتب بسالبه، والصافي يقول إنه خُصم: هو الرسمُ نفسُه
        if ($child['dataset'] === 'payout_items' && isset($values['amount'], $values['fee'], $values['net']) && BigDecimal::of($values['fee'])->isNegative() && BigDecimal::of($values['amount'])->plus($values['fee'])->isEqualTo($values['net'])) {
            $values['fee'] = (string) BigDecimal::of($values['fee'])->abs();
        }

        // ما ليس عن شيءٍ ليس عن دفعةٍ أيضاً
        if (isset($child['columns']['for_key']['from'], $child['columns']['for_kind']['is']) && ! isset($values['for_key'])) unset($values['for_kind']);

        $names = [];
        foreach (self::NAMES_A_PART as $name) if (isset($values[$name])) $names[] = $values[$name];

        return [...$this->empties((string) $at, $child['columns'], $cells), ...$values, 'key' => mb_substr($names === [] ? (string) $at : implode(':', $names), 0, 180)];
    }

    /**
     * حقولٌ لها هنا عمودٌ لا شيءَ فيه. يقول الملفُّ إنّها لا تُعرف، وذلك أكثرُ من ألّا يكون لها عمود.
     *
     * @param  string  $of  أعمدةُ ماذا هي: المستندِ كلِّه، أو جزءٍ منه بموضعه
     * @param  array<string, array<string, mixed>>  $columns
     * @param  array<string, string>  $cells
     * @return array<string, null>
     */
    private function empties(string $of, array $columns, array $cells): array
    {
        $empty = [];
        $this->headings[$of] ??= array_map(static fn (array $told): array => Shape::headingsOf($told, withPlus: false), $columns);
        foreach ($this->headings[$of] as $field => $headings) {
            foreach ($headings as $heading) {
                if (! array_key_exists($heading, $cells)) continue;
                $empty[$field] = null;

                break;
            }
        }

        return $empty;
    }

    /**
     * @param  array<string, array<string, mixed>>  $columns
     * @param  array<string, string>  $cells
     */
    private function isMissing(Dataset $dataset, array $columns, array $cells): bool
    {
        return Arr::some(['amount', 'quantity'], fn (string $field): bool => ($dataset->fields[$field]->isRequired ?? false) && isset($columns[$field]['from']) && $this->said($columns[$field], $cells) === '');
    }

    /**
     * @param  array<string, array<string, mixed>>  $columns
     * @param  array<string, string>  $cells
     * @return array<string, mixed>
     */
    private function values(Dataset $dataset, array $columns, array $cells, string $before, bool $mayMiss = false): array
    {
        $values = [];
        $beside = null;

        foreach ($columns as $key => $told) {
            [$value, $currency] = $this->value($dataset->fields[$key], $told, $cells, $before);
            if ($value !== null) $values[$key] = $value;
            if ($currency === null) continue;

            $beside = match (true) {
                // علامةٌ تستعملها عدّةٌ تقول أقلَّ من ثلاثة أحرف، وتصحّ مع بعضها
                $beside === null, Amounts::goesWith($beside, $currency) => $currency,
                Amounts::goesWith($currency, $beside) => $beside,
                default => throw new Unreadable('two_currencies', $before . $key),
            };
        }

        if (isset($dataset->fields['currency'])) {
            // جزءٌ لا يقول عملتَه عملتُه عملةُ ما هو منه، لا عملةُ المصدر
            $currency = $values['currency'] ?? ($beside === null || Amounts::isOpen($beside) ? null : $beside) ?? ($before === '' ? null : $this->above) ?? $this->shape->currency ?? $this->currency;
            if ($currency !== null && $beside !== null && ! Amounts::goesWith($beside, $currency)) throw new Unreadable('two_currencies', $before . 'currency');
            if ($currency !== null) $values['currency'] = $currency;
            elseif ($dataset->fields['currency']->isRequired) throw new Unreadable('currency_unknown', $before . 'currency');
        } elseif ($beside !== null && ($this->above === null || ! Amounts::goesWith($beside, $this->above))) {
            throw new Unreadable($this->above === null ? 'currency_unknown' : 'two_currencies', $before === '' ? $this->dataset->key : rtrim($before, '.'));
        }

        foreach ($mayMiss ? [] : $dataset->required() as $field) if (! isset($values[$field])) throw new Unreadable('nothing_there', $before . $field);

        return $values;
    }

    /**
     * @param  array<string, mixed>  $told
     * @param  array<string, string>  $cells
     * @return array{0: mixed, 1: ?string}
     */
    private function value(Field $field, array $told, array $cells, string $before): array
    {
        try {
            // كلفتان لشحنةٍ واحدةٍ يقولهما الحقلُ نفسُه، ولكلٍّ كلمتُه
            if (array_key_exists('is', $told)) return $this->fixed[$before . $field->key . '=' . json_encode($told['is'])] ??= $this->fixed($field, $told['is']);
            if (($told['asked'] ?? false) === true) return $this->fixed($field, $this->given[$field->key] ?? throw new Unreadable('not_told', $field->key));
            if (isset($told['in']) || isset($told['out'])) return $this->eitherWay($field, trim($cells[$told['in'] ?? ''] ?? ''), trim($cells[$told['out'] ?? ''] ?? ''));

            $said = $this->said($told, $cells);
            if ($field->type === 'one_of' && $said !== '') {
                $plain = TableFile::plain($said);
                $ours = $this->ours($before . $field->key, $told)[$plain] ?? Kinds::wordsOf($before === '' ? $this->dataset->key : rtrim($before, '.'), $field->key)[$plain] ?? null;
                if ($ours === null && isset($told['else'])) $ours = in_array(str_replace([' ', '-'], '_', mb_strtolower($said)), $field->words, true) ? null : $told['else'];
                $said = (string) ($ours ?? $said);
            }

            // حيث لا يكون السطرُ عن دفعةٍ يكتب بعضُهم رقماً من أصفار
            if ($field->key === 'for_key' && preg_match('/^[0-]{8,}$/D', $said) === 1) $said = '';
            if (isset($told['last'])) $said = mb_substr((string) preg_replace('/\D/', '', Digits::of($said)), -(int) $told['last']);

            [$value, $currency] = $this->cells->read($field, $said);
            if (isset($told['plus']) && is_string($value) && is_numeric($value)) {
                [$more] = $this->cells->read($field, trim($cells[$told['plus']] ?? ''));
                if (is_string($more) && is_numeric($more)) $value = (string) BigDecimal::of($value)->plus($more);
            }

            if (isset($told['side']) && is_string($value)) $value = $this->onItsSide($field, $value, $told['side'], $cells);

            return [($told['minus'] ?? false) === true && is_string($value) && is_numeric($value) ? (string) BigDecimal::of($value)->negated() : $value, $currency];
        } catch (Unreadable $why) {
            throw $before === '' ? $why : new Unreadable($why->why, $before . $why->field);
        }
    }

    /**
     * ما كتبه شخصٌ بيده كُتب بطريقتنا: السنةُ أوّلاً، والنقطةُ قبل الكسر.
     *
     * @return array{0: mixed, 1: ?string}
     */
    private function fixed(Field $field, mixed $is): array
    {
        $nobody = static fn (string $said): string => throw new Unreadable('not_from_a_table');

        return is_bool($is) ? [$is, null] : (new Cells(WrittenDays::YEAR_FIRST, Amounts::POINT, $this->shape->zone ?? 'UTC', $nobody))->read($field, (string) $is);
    }

    /**
     * عمودان، لما دخل ولما خرج. وامتلاؤهما معاً ليس حركةً يقرؤها أحد.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function eitherWay(Field $field, string $in, string $out): array
    {
        [$came, $one] = $in === '' ? [null, null] : $this->cells->read($field, $in);
        [$went, $other] = $out === '' ? [null, null] : $this->cells->read($field, $out);
        $isNought = static fn (?string $amount): bool => $amount === null || BigDecimal::of($amount)->isZero();

        return match (true) {
            $came === null && $went === null => [null, null],
            $isNought($went) => [$came ?? '0', $one ?? $other],
            $isNought($came) => [$this->gone((string) $went), $other ?? $one],
            default => throw new Unreadable('on_both_sides', $field->key),
        };
    }

    /** ما يقوله مبلغٌ في جهة الخارج. وسالبُه إمّا خارجٌ كُتب بإشارته، وإمّا ردّ: يقوله العمودُ كلُّه ويُسأل عنه */
    private function gone(string $amount): string
    {
        $went = BigDecimal::of($amount);

        return (string) ($went->isNegative() && $this->isBack ? $went->abs() : $went->abs()->negated());
    }

    /**
     * مبلغٌ يقول عمودٌ بجانبه أداخلٌ هو أم خارج. وحيث لا يقول شيئاً أو يقول ما لا يُعرف لا يُخمَّن.
     *
     * @param  array<string, string>  $cells
     */
    private function onItsSide(Field $field, string $amount, string $heading, array $cells): string
    {
        if (BigDecimal::of($amount)->isZero()) return $amount;
        $said = trim($cells[$heading] ?? '');

        return match (Sides::of($said)) {
            Sides::OUT => $this->gone($amount),
            Sides::IN => $amount,
            default => throw new Unreadable($said === '' ? 'nothing_there' : 'word_not_known', $field->key),
        };
    }

    /**
     * @param  array<string, mixed>  $told
     * @param  array<string, string>  $cells
     */
    private function said(array $told, array $cells): string
    {
        foreach ((array) ($told['from'] ?? []) as $heading) if (trim($cells[$heading] ?? '') !== '') return trim($cells[$heading]);

        return '';
    }

    /**
     * @param  array<string, mixed>  $told
     * @return array<string, string>
     */
    private function ours(string $field, array $told): array
    {
        if (isset($this->words[$field])) return $this->words[$field];

        $this->words[$field] = [];
        foreach (is_array($told['words'] ?? null) ? $told['words'] : [] as $theirs => $ours) $this->words[$field][TableFile::plain((string) $theirs)] = (string) $ours;

        return $this->words[$field];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, list<array<string, mixed>>>  $children
     * @return array<string, mixed>
     */
    private function sums(array $values, array $children): array
    {
        foreach ($this->shape->columns as $key => $told) {
            if (! isset($told['sum'])) continue;

            [$child, $field] = explode('.', $told['sum'], 2);
            $sum = BigDecimal::zero();
            foreach ($children[$child] ?? [] as $line) {
                if (isset($told['of']) && ($line['kind'] ?? null) !== $told['of']) continue;
                if (! isset($line[$field])) throw new Unreadable('nothing_there', $told['sum']);
                if (($line['currency'] ?? $values['currency'] ?? null) !== ($values['currency'] ?? $line['currency'] ?? null)) throw new Unreadable('two_currencies', $told['sum']);

                $sum = $sum->plus((string) $line[$field]);
            }
            $values[$key] = (string) (($told['minus'] ?? false) === true ? $sum->negated() : $sum);
        }

        return $values;
    }

    /**
     * رقمُ السطر كما يقوم به هنا. وما فيه رقمُ بطاقةٍ أو ما يُوصَل به إلى أحدٍ ليس رقماً.
     *
     * @param  array<string, string>  $cells
     * @return ?string null لحركةٍ لا يصلح رقمُها: تُعرف ممّا تقوله
     */
    private function numberOf(array $cells): ?string
    {
        $isAsked = ($this->shape->key['asked'] ?? false) === true;
        $parts = $isAsked ? [mb_substr(TableFile::seen($this->given['key'] ?? ''), 0, LongKey::MOST)] : array_map(fn (string $heading): string => $this->partOf($heading, $cells), array_values((array) ($this->shape->key['from'] ?? [])));
        [$said, $key, $isAMovement] = [implode('|', $parts), LongKey::of($parts), $this->dataset->key === 'movements'];

        $why = match (true) {
            implode('', $parts) === '' => throw new Unreadable($isAsked ? 'not_told' : 'nothing_there', 'key'),
            preg_match('/^\d(?:\.\d+)?[eE]\+?\d+$/D', $said) === 1 => throw new Unreadable('number_lost_its_digits', 'key'),
            mb_strlen($key) > LongKey::MOST => throw new Unreadable('too_long', 'key'),
            ($isAMovement || ! Unwelcome::isACard($said)) && Unwelcome::without($said) !== $said => 'card_number',
            // ما طال فقامت بصمتُه مكانَه يُنظر فيما كُتب قبلها
            $key === $said ? Intake::keyOf($key) === null : Persons::isReachedBy($said) => 'key_not_usable',
            default => null,
        };

        return $why === null ? $key : ($isAMovement ? null : throw new Unreadable($why, 'key'));
    }

    /**
     * ما يضيفه عمودٌ إلى رقم، بلا ما لا يُرى فيه. واليومُ نفسُه هو نفسُه كيفما كتبه الملفُّ التالي.
     *
     * @param  array<string, string>  $cells
     */
    private function partOf(string $heading, array $cells): string
    {
        $day = $this->shape->columns['on_day'] ?? [];
        $isTheDay = count((array) ($this->shape->key['from'] ?? [])) > 1 && ($day['from'] ?? null) === [$heading] && $this->dataset->fields['on_day']->type === 'day';
        $said = $isTheDay ? $this->value($this->dataset->fields['on_day'], $day, $cells, '')[0] : null;

        return is_string($said) ? $said : TableFile::seen($cells[$heading] ?? '');
    }

    /**
     * الرقمُ الذي يعطيه الجدولُ للصفّ، أو رقمٌ يُصنع ممّا يقوله.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, string>  $cells
     * @return array{0: string, 1: ?string} ومعه رقمُ الحركة حيث لغيرها رقمُها أيضاً
     */
    private function keyOf(array $values, array $cells): array
    {
        $key = $this->shape->key === null ? null : $this->numberOf($cells);

        if ($key !== null) {
            $mark = hash('xxh128', $key, true);
            if (isset($this->met[$mark])) throw new Unreadable('twice_in_the_file', 'key');
            $this->met[$mark] = true;

            return [$key, $this->dataset->key === 'movements' ? MadeKey::apart($key, $values) : null];
        }

        $made = MadeKey::of($this->dataset->key, $values);
        $mark = hash('xxh128', $made, true);
        $place = $this->met[$mark] = (int) ($this->met[$mark] ?? 0) + 1;
        if ($place > 1 && ! in_array($this->dataset->key, Shape::MAY_REPEAT, true)) throw new Unreadable('twice_in_the_file', 'key');

        return [MadeKey::placed($made, $place), null];
    }

    /**
     * سطرٌ خاناتُه أكثرُ من الأعمدة قُطع في غير مواضعه، ولا يعرف أحدٌ أين.
     *
     * @param  array<string, string>  $cells
     */
    private static function isWhole(array $cells): void
    {
        if (isset($cells[Table::WRONG])) throw new Unreadable($cells[Table::WRONG]);
    }
}
