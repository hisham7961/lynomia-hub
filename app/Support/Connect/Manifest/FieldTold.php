<?php

namespace App\Support\Connect\Manifest;

use App\Support\Fabric\Datasets\Field;
use Illuminate\Support\Arr;

/**
 * ما يقوله البيانُ عن حقلٍ واحد: أين تقف القيمةُ وكيف تُقرأ، بالكلمات القليلة الموجودة لذلك.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/FieldTold.php
 */
final readonly class FieldTold
{
    public const PLACE = 'place';

    /** عملةُ المصدر، حيث لا يسمّي المزوّدُ عملةً مع المبلغ. */
    public const SOURCE = 'source';

    /** رقمُ الصفّ داخل أصله، حيث لا يعطي المزوّدُ التابعَ رقماً. */
    public const NTH = 'nth';

    /**
     * @param  string  $from  `place` أو `source` أو `nth` أو واحدٌ من `ManifestCheck::FROM`
     * @param  mixed  $what  الموضعُ، أو المواضعُ، أو القيمةُ نفسُها
     * @param  string  $as  الكلمةُ التي يُقرأ بها
     * @param  ?string  $param  ما بعد النقطتين فيها
     * @param  array<string, string>|null  $words  كلماتُنا لكلماتهم
     * @param  ?int  $olderThan  أيّامٌ بعد اليوم الذي يُقرأ منه، بعدها تقول الرايةُ «نعم»
     * @param  ?int  $youngerThan  العكس: كذا يوماً تقول الرايةُ «نعم» ثم لا
     * @param  array<string, int>  $places  كم منزلةً يعدّ بها هذا المزوّدُ عملةً، حيث يخالف ISO 4217
     * @param  ?string  $under  ما يقف قبل القيمة مع نقطتين
     */
    private function __construct(
        public Field $field,
        public string $from,
        public mixed $what,
        public string $as,
        public ?string $param,
        public ?array $words,
        public ?string $else,
        public ?int $last,
        public bool $isTurned,
        public string $currencyField,
        public ?int $olderThan = null,
        public array $places = [],
        public ?string $under = null,
        public ?int $youngerThan = null,
    ) {}

    /** هل يقول كم مضى على يومه، لا ما يقف هناك. */
    public function isByAge(): bool
    {
        return $this->olderThan !== null || $this->youngerThan !== null;
    }

    public function needsACurrency(): bool
    {
        return $this->as === 'money' && $this->param === 'minor';
    }

    /** الموضعُ الواحد الذي يُقال به إنّ القيمةَ غائبة، أو null حيث تُجمع من أكثرَ من موضع. */
    public function place(): ?string
    {
        return $this->from === self::PLACE ? $this->what : null;
    }

    /** @return list<string> كلُّ موضعٍ في الصفّ تُقرأ منه. وغيابُ واحدٍ من `any_of` جوابٌ أيضاً */
    public function places(): array
    {
        return match ($this->from) {
            self::PLACE, 'list_of' => [$this->what],
            // ما بعد الأوّل يُبحث عنه في كلِّ شيءٍ وُجد هناك.
            'map_of' => [is_array($this->what) ? $this->what[0] : $this->what],
            'sum_of' => array_map(self::unsigned(...), array_values($this->what)),
            'first_of', 'join' => array_values($this->what),
            default => [],
        };
    }

    /** موضعٌ في مجموعٍ قد يُكتب قبله `-`: مبلغُه يُطرح. */
    public static function unsigned(mixed $place): mixed
    {
        return is_string($place) && str_starts_with($place, '-') ? substr($place, 1) : $place;
    }

    /** هل لا يُصنع إلا من كلِّ مواضعه معاً. */
    public function needsEveryPlace(): bool
    {
        return in_array($this->from, ['sum_of', 'join'], true);
    }

    public static function whyNot(Field $field, mixed $told): ?string
    {
        if (is_string($told)) {
            $told = [$told];
        }

        if (! is_array($told) || $told === []) {
            return 'not_a_place';
        }

        if ($told === ['source']) {
            return $field->type === 'currency' ? null : 'not_a_place';
        }

        if ($told === ['source_key']) {
            return in_array($field->type, ['key', 'text'], true) ? null : 'not_a_place';
        }

        if ($told === ['nth']) {
            return $field->type === 'key' ? null : 'not_a_place';
        }

        $named = array_filter($told, is_string(...), ARRAY_FILTER_USE_KEY);
        $words = array_values(array_diff_key($told, $named));
        $from = array_values(array_intersect(ManifestCheck::FROM, array_keys($named)));

        if (array_diff(array_keys($named), [...ManifestCheck::FROM, 'one_of', 'else', 'of', 'says', 'older_than', 'younger_than', 'places', 'under']) !== [] || count($from) > 1) {
            return 'unknown_word';
        }

        if ($from === []) {
            if (! Place::isOne($words[0] ?? null)) {
                return 'not_a_place';
            }

            array_shift($words);
        } elseif ($from[0] === 'is') {
            if (! is_scalar($named['is'])) {
                return 'not_a_place';
            }
        } elseif (in_array($from[0], ['first_of', 'any_of', 'sum_of', 'join'], true)) {
            $isTurned = false;

            if ($from[0] === 'sum_of' && is_array($named['sum_of'])) {
                $isTurned = array_map(self::unsigned(...), $named['sum_of']) !== $named['sum_of'];
                $named['sum_of'] = array_map(self::unsigned(...), $named['sum_of']);
            }

            if (! is_array($named[$from[0]]) || count($named[$from[0]]) < 1 || ! array_is_list($named[$from[0]]) || Arr::some($named[$from[0]], static fn (mixed $one): bool => ! Place::isOne($one))) {
                return 'not_a_place';
            }

            $several = array_filter($named[$from[0]], static fn (string $one): bool => Place::read($one)->findsSeveral());

            // المجموعُ وحده يُصنع من أشياء قائمةٍ كلِّها، والموضعُ الواحدُ لا يحتاج كلمةً للكثير إلا إن قُلب مبلغُه.
            if ($several === [] ? count($named[$from[0]]) < 2 && ! $isTurned : $from[0] !== 'sum_of') {
                return 'not_a_place';
            }
        } elseif ($from[0] === 'list_of' ? ! Place::isOne($named['list_of']) : ! (Place::isOne($named['map_of']) || (is_array($named['map_of']) && count($named['map_of']) === 3 && Arr::every($named['map_of'], Place::isOne(...))))) {
            return 'not_a_place';
        }

        // اليومُ الذي قيل الشيءُ عنه يقول وحده أما زال المصدرُ يغيّره.
        $age = $named['older_than'] ?? $named['younger_than'] ?? null;

        if ($age !== null) {
            return $field->type !== 'flag' || $from !== [] || isset($named['one_of']) || isset($named['older_than'], $named['younger_than']) || ! is_int($age) || $age < 1 || $age > 400
                || count($words) > 1 || ($words !== [] && (! is_string($words[0]) || preg_match('/^(?:day|moment)(?::[^{}]{1,40})?$/D', $words[0]) !== 1)) ? 'wrong_kind' : null;
        }

        if (isset($named['any_of']) && ($field->type !== 'flag' || $words !== [] || isset($named['one_of']))) {
            return 'wrong_kind';
        }

        if (isset($named['under']) && ($field->type !== 'key' || ! is_string($named['under']) || preg_match('/^[a-z][a-z0-9_]{0,30}$/D', $named['under']) !== 1)) {
            return 'wrong_kind';
        }

        $as = null;

        foreach ($words as $word) {
            if (! is_string($word) || preg_match(ManifestCheck::SHAPES, $word) !== 1) {
                return 'unknown_word';
            }

            $is = explode(':', $word, 2)[0];

            if (! in_array($is, ['minus', 'last'], true)) {
                if ($as !== null) {
                    return 'read_twice';
                }

                $as = $is;
            }
        }

        $may = ManifestCheck::READ_AS[$field->type];

        if (in_array($field->type, ['list', 'map'], true)) {
            return in_array($may[0], $from, true) && ($field->type === 'list' ? $as === null : in_array($as, [null, 'money', 'decimal'], true)) ? null : 'wrong_kind';
        }

        if (in_array($from[0] ?? null, ['list_of', 'map_of'], true) || (($from[0] ?? null) === 'sum_of' && ! in_array($may[0], ['money', 'decimal', 'integer'], true))) {
            return 'wrong_kind';
        }

        if ($field->type === 'person') {
            return $as === 'person' && ! isset($named['is']) ? null : 'person_as_told';
        }

        // لا يُحفظ شيءٌ عن شخصٍ كما قيل، في أيِّ حقلٍ وُضع.
        if ($as !== null && ! in_array($as, $may, true)) {
            return 'wrong_kind';
        }

        if (isset($named['places']) && (! in_array('money:minor', $words, true) || ! is_array($named['places']) || $named['places'] === []
            || Arr::some($named['places'], static fn (mixed $places, int|string $currency): bool => preg_match('/^[A-Z]{3}$/D', (string) $currency) !== 1 || ! in_array($places, [0, 1, 2, 3, 4], true)))) {
            return 'wrong_kind';
        }

        if ($field->type === 'one_of') {
            $given = isset($named['one_of']) ? (array) $named['one_of'] : (isset($named['is']) ? [$named['is']] : []);

            if ($given === [] || array_diff(array_map(strval(...), array_values($given)), $field->words) !== [] || (isset($named['else']) && ! in_array($named['else'], $field->words, true))) {
                return 'not_our_word';
            }

            return null;
        }

        return isset($named['one_of']) && ! in_array($field->type, ['flag', 'text'], true) ? 'wrong_kind' : null;
    }

    public static function read(Field $field, mixed $told): self
    {
        $told = is_string($told) ? [$told] : $told;

        if (in_array($told, [['source'], ['source_key'], ['nth']], true)) {
            return new self($field, $told[0], null, $told[0] === 'source' ? 'currency' : 'text', null, null, null, null, false, 'currency');
        }

        $named = array_filter($told, is_string(...), ARRAY_FILTER_USE_KEY);
        $words = array_values(array_diff_key($told, $named));
        $from = array_values(array_intersect(ManifestCheck::FROM, array_keys($named)))[0] ?? self::PLACE;
        $what = $from === self::PLACE ? array_shift($words) : $named[$from];
        [$as, $param, $last, $isTurned] = [null, null, null, false];

        foreach ($words as $word) {
            [$is, $of] = [...explode(':', $word, 2), null];

            match ($is) {
                'minus' => $isTurned = true,
                'last' => $last = (int) $of,
                default => [$as, $param] = [$is, $of],
            };
        }

        return new self(
            $field, $from, $what, $as ?? match (true) {
                $field->type === 'map' => 'decimal',
                // حيث يكتب الناسُ ما يشاؤون لا يدخل إلا ما اتُّفق عليه من كلمات.
                $field->type === 'text' && isset($named['one_of']) => 'one_of',
                default => ManifestCheck::READ_AS[$field->type][0],
            }, $param,
            isset($named['one_of']) ? array_combine(array_map(static fn (int|string $theirs): string => self::plain($theirs), array_keys($named['one_of'])), array_map(static fn (mixed $ours): string => is_bool($ours) ? ($ours ? '1' : '0') : (string) $ours, array_values($named['one_of']))) : null,
            isset($named['else']) ? (string) $named['else'] : null, $last, $isTurned, (string) ($named['of'] ?? 'currency'), $named['older_than'] ?? null, $named['places'] ?? [], $named['under'] ?? null, $named['younger_than'] ?? null,
        );
    }

    /** كلمةُ مزوّدٍ كما تُقارن: الكبيرُ والصغيرُ سواء، والرايةُ والرقمُ كذلك. */
    public static function plain(mixed $theirs): string
    {
        return is_bool($theirs) ? ($theirs ? 'true' : 'false') : mb_strtolower(trim((string) $theirs));
    }
}
