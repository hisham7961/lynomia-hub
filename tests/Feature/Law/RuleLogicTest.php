<?php

namespace Tests\Feature\Law;

use App\Support\Law\Rules\Held;
use App\Support\Law\Rules\RuleGrammar;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * كلُّ مقارنةٍ على كلِّ حالٍ لما نعرفه. والجوابُ المنتظَر لا يُنقل من المقيِّم: يُملأ المجهولُ بكلِّ ما قد يكونه، فإن اتّفقت الأحوالُ
 * كلُّها على جوابٍ فهو الجواب، وإلا فلا نعرف
 */
class RuleLogicTest extends TestCase
{
    private const INPUTS = [
        'n' => ['label' => 'عدد', 'type' => 'whole', 'many' => false],
        'd' => ['label' => 'يوم', 'type' => 'date', 'many' => false],
        'm' => ['label' => 'مبلغ', 'type' => 'amount', 'many' => false],
        't' => ['label' => 'نصّ', 'type' => 'text', 'many' => false],
        's' => ['label' => 'حصص', 'type' => 'percent', 'many' => true],
        'c' => ['label' => 'دول', 'type' => 'country', 'many' => true],
    ];

    /** ما قد يكونه المجهول، وفيه ما يصدق على كلِّ مقارنةٍ وما يكذّبها */
    private const MAY_BE = ['n' => ['1', '5', '9'], 'd' => ['2027-01-01', '2027-05-05', '2027-09-09'], 'm' => ['1', '5', '9'], 't' => ['أ', 'ب', 'ج'], 's' => ['1', '5', '9'], 'c' => ['KW', 'SA', 'AE']];

    private const ORDER = ['>=', '>', '<=', '<'];

    /** @return iterable<string, array{0: string, 1: string, 2: string, 3: ?list<?string>, 4: bool, 5: string}> */
    public static function table(): iterable
    {
        foreach (self::INPUTS as $k => $in) {
            [$a, $mid, $z] = self::MAY_BE[$k];
            $states = ['معلوم: أدنى' => [[$a], true], 'معلوم: مثلُه' => [[$mid], true], 'معلوم: أعلى' => [[$z], true], 'مجهول' => [null, true], 'محجوب' => ['hidden', true], 'غيرُ واضح' => ['unclear', true]];
            if ($in['many']) $states += [
                'فارغةٌ مغلقة' => [[], true], 'كلُّها مجهول' => [[null], true], 'بعضُها مجهول، وفيها مثلُه' => [[$mid, null], true], 'بعضُها مجهول، وليس فيها' => [[$a, null], true],
                'مفتوحة، وفيها مثلُه' => [[$mid], false], 'مفتوحة، وليس فيها' => [[$a], false], 'مفتوحةٌ وبعضُها مجهول' => [[$z, null], false], 'معلومةٌ مختلطة' => [[$a, $mid, $z], true],
            ];
            foreach (array_keys(RuleGrammar::OPS) as $op) {
                if (in_array($op, self::ORDER, true) && in_array($in['type'], ['text', 'country'], true)) continue;
                foreach ($in['many'] ? ['any', 'all'] : ['one'] as $of) foreach ($states as $name => [$values, $closed]) {
                    yield "{$in['label']} {$of} {$op}: {$name}" => [$k, $of, $op, is_array($values) ? $values : null, $closed, is_string($values) ? $values : 'missing'];
                }
            }
        }
    }

    /** @param ?list<?string> $values */
    #[DataProvider('table')]
    public function test_the_answer_is_what_every_possible_world_agrees_on(string $k, string $of, string $op, ?array $values, bool $closed, string $state): void
    {
        $unit = $k === 'm' ? 'KWD' : null;
        $h = match (true) {
            $values !== null => self::INPUTS[$k]['many'] ? Held::set($values, $closed) : Held::one((string) $values[0], $unit),
            $state === 'hidden' => Held::hidden(), $state === 'unclear' => Held::unclear('قيمتان'), default => Held::missing('لم يُكتب'),
        };
        [$a, $mid] = self::MAY_BE[$k];
        $of5 = in_array($op, ['known', 'missing'], true) ? [] : (str_contains($op, 'in') ? [$a, $mid] : [$mid]);
        $test = ['test' => ['input' => $k, 'of' => $of, 'op' => $op, 'values' => $of5] + ($unit === null ? [] : ['unit' => $unit])];
        $want = self::expected($k, $of, $op, $of5, $values, $closed, $state);
        $flip = ['yes' => 'no', 'no' => 'yes', 'unknown' => 'unknown'];

        $this->assertSame($want, RuleGrammar::judge($test, self::INPUTS, [$k => $h]));
        $this->assertSame($flip[$want], RuleGrammar::judge(['not' => $test], self::INPUTS, [$k => $h]));
        // ومع جوابٍ معلومٍ بجواره: «الكلّ» تسقط بلا، و«أيٌّ» تصحّ بنعم، وما بينهما يبقى كما هو
        $yes = ['always' => true];
        $this->assertSame($want, RuleGrammar::judge(['all' => [$yes, $test]], self::INPUTS, [$k => $h]));
        $this->assertSame('no', RuleGrammar::judge(['all' => [['not' => $yes], $test]], self::INPUTS, [$k => $h]));
        $this->assertSame('yes', RuleGrammar::judge(['any' => [$yes, $test]], self::INPUTS, [$k => $h]));
        $this->assertSame($want, RuleGrammar::judge(['any' => [['not' => $yes], $test]], self::INPUTS, [$k => $h]));
    }

    /** @param list<string> $of5 @param ?list<?string> $values */
    private static function expected(string $k, string $of, string $op, array $of5, ?array $values, bool $closed, string $state): string
    {
        if ($op === 'known' || $op === 'missing') {
            $written = match (true) {
                $values !== null => ! $closed || in_array(null, $values, true) ? 'unknown' : 'yes',
                default => $state === 'missing' ? 'no' : 'unknown',
            };

            return $op === 'known' ? $written : ['yes' => 'no', 'no' => 'yes', 'unknown' => 'unknown'][$written];
        }
        // «كلُّها» في قائمةٍ فارغة: لا يُحكم بما لا وجودَ له
        if ($values === [] && $of === 'all') return 'unknown';
        $said = [];
        foreach (self::worlds($k, $values, $closed) as $world) {
            $each = array_map(fn (string $v) => self::holds($k, $v, $op, $of5), $world);
            $said[($of === 'any' ? in_array(true, $each, true) : ! in_array(false, $each, true)) ? 'yes' : 'no'] = true;
        }

        return count($said) === 1 ? (string) array_key_first($said) : 'unknown';
    }

    /** @param ?list<?string> $values @return list<list<string>> */
    private static function worlds(string $k, ?array $values, bool $closed): array
    {
        $worlds = [[]];
        foreach ($values ?? [null] as $v) {
            $next = [];
            foreach ($worlds as $w) foreach ($v === null ? self::MAY_BE[$k] : [$v] as $x) $next[] = [...$w, $x];
            $worlds = $next;
        }
        if (! $closed) foreach ($worlds as $w) foreach (self::MAY_BE[$k] as $x) $worlds[] = [...$w, $x];

        return $worlds;
    }

    /** @param list<string> $of5 */
    private static function holds(string $k, string $v, string $op, array $of5): bool
    {
        $c = array_search($v, self::MAY_BE[$k], true) <=> array_search($of5[0], self::MAY_BE[$k], true);

        return match ($op) {
            '=' => $c === 0, '!=' => $c !== 0, '>' => $c > 0, '>=' => $c >= 0, '<' => $c < 0, '<=' => $c <= 0,
            'in' => in_array($v, $of5, true), 'not_in' => ! in_array($v, $of5, true),
            default => throw new \LogicException($op),
        };
    }

    public function test_a_value_that_does_not_read_or_has_another_currency_is_unknown_to_every_operator(): void
    {
        foreach (array_keys(RuleGrammar::OPS) as $op) {
            $values = in_array($op, ['known', 'missing'], true) ? [] : ['5'];
            $n = ['test' => ['input' => 'n', 'of' => 'one', 'op' => $op, 'values' => $values]];
            $this->assertSame('unknown', RuleGrammar::judge($n, self::INPUTS, ['n' => Held::one('خمسةٌ أو ستّة')]), $op);
            $this->assertSame('unknown', RuleGrammar::judge($n, self::INPUTS, []), $op);
            $m = ['test' => ['input' => 'm', 'of' => 'one', 'op' => $op, 'values' => $values, 'unit' => 'KWD']];
            $this->assertSame('unknown', RuleGrammar::judge($m, self::INPUTS, ['m' => Held::one('5')]), $op . ' بلا عملة');
            if ($values !== []) $this->assertSame('unknown', RuleGrammar::judge($m, self::INPUTS, ['m' => Held::one('5', 'SAR')]), $op . ' بعملةٍ أخرى');
        }
    }
}
