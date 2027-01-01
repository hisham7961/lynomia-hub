<?php

namespace Tests\Feature\Review34;

use App\Support\Law\Rules\Held;
use App\Support\Law\Rules\RuleGrammar as G;
use Tests\TestCase;

/**
 * النظرةُ الثانية في المقيِّم: شروطٌ متداخلةٌ عشوائية، ومقارنٌ مكتوبٌ من جديد يجرّب كلَّ ما قد يكونه المجهول. جوابٌ قاطعٌ يجب أن
 * يصحّ في كلِّ حال. وحين لا يتكرّر سؤالٌ في الشرط فالعكسُ أيضاً: ما اتّفقت عليه الأحوالُ لا يُقال عنه «لا نعرف»
 */
class SecondLookLogicTest extends TestCase
{
    /** النوعُ، والقيمُ بترتيبها، وكيف قد تُكتب. ولا يُسأل عن طرفيها (إلا نعم ولا)، فكلُّ مقارنةٍ قد تصدق وقد تكذب */
    private const IN = [
        'w' => ['whole', false, ['1', '3', '10', '20'], ['3' => '٣', '10' => '010']],
        'd' => ['date', false, ['2026-12-31', '2027-02-28', '2027-03-01', '2028-02-29'], []],
        'a' => ['amount', false, ['0', '9.5', '10', '100'], ['10' => '10.000']],
        'y' => ['yesno', false, ['yes', 'no'], ['yes' => 'نعم']],
        't' => ['text', false, ['ج', 'Abc', 'ب', '7'], ['Abc' => ' aBC ', '7' => '٧']],
        'c' => ['country', true, ['QA', 'KW', 'SA', 'AE'], []],
        'p' => ['percent', true, ['1', '9', '25', '100'], ['25' => '25.0']],
    ];

    private const ORDER = ['<', '<=', '>', '>='];

    /** @return array<string, array<string, mixed>> */
    private static function inputs(): array
    {
        return array_map(fn ($x) => ['label' => 'س', 'type' => $x[0], 'many' => $x[1]], self::IN);
    }

    private static function pick(array $of): mixed
    {
        return $of[mt_rand(0, count($of) - 1)];
    }

    /** @return array{0: Held, 1: list<array{0: list<string>, 1: bool}>} ما نعرفه، وكلُّ [قيمٍ، أمكتوبةٌ كلُّها] قد يكونها */
    private static function know(string $k): array
    {
        [$type, $many, $all, $as] = self::IN[$k];
        $say = fn (string $v) => isset($as[$v]) && mt_rand(0, 1) ? $as[$v] : $v;
        $any = [];
        if (! $many) {
            foreach ($all as $v) foreach ([true, false] as $w) $any[] = [[$v], $w];
            $v = self::pick($all);

            return match (mt_rand(0, 5)) {
                0 => [Held::missing('-'), array_values(array_filter($any, fn ($x) => ! $x[1]))],
                1 => [Held::unclear('-'), $any],
                2 => [Held::hidden(), $any],
                // بعملةٍ أخرى: مكتوبٌ، ولا يُقارَن
                3 => $type === 'amount' ? (mt_rand(0, 1) ? [Held::one($v), $any] : [Held::one($v, 'SAR'), array_values(array_filter($any, fn ($x) => $x[1]))]) : ($type === 'text' ? [Held::unclear('-'), $any] : [Held::one('؟؟'), $any]),
                default => [Held::one($say($v), $type === 'amount' ? 'KWD' : null), [[[$v], true]]],
            };
        }
        $sets = [[]];
        foreach ($all as $v) foreach ($sets as $s) $sets[] = [...$s, $v];
        $every = [];
        foreach ($sets as $s) foreach ([true, false] as $w) $every[] = [$s, $w];
        $r = mt_rand(0, 7);
        if ($r === 0) return [Held::missing('-'), array_map(fn ($s) => [$s, false], $sets)];
        if ($r === 1) return [Held::hidden(), $every];
        if ($r === 2) return [Held::unclear('-'), $every];
        $mine = [];
        for ($i = mt_rand(1, 3); $i > 0; $i--) $mine[] = mt_rand(0, 3) === 0 ? null : self::pick($all);
        $closed = (bool) mt_rand(0, 1);
        $worlds = [[]];
        foreach ($mine as $v) $worlds = array_merge(...array_map(fn ($w) => array_map(fn ($x) => [...$w, $x], $v === null ? $all : [$v]), $worlds));
        if (! $closed) $worlds = array_merge($worlds, ...array_map(fn ($w) => array_map(fn ($s) => [...$w, ...$s], $sets), $worlds));
        $sure = $closed && ! in_array(null, $mine, true);

        return [Held::set(array_map(fn ($v) => $v === null ? null : $say($v), $mine), $closed), array_merge(...array_map(fn ($w) => $sure ? [[$w, true]] : [[$w, true], [$w, false]], $worlds))];
    }

    private static function ask(string $k): array
    {
        [$type, $many, $all] = self::IN[$k];
        $op = self::pick(array_values(array_filter(array_keys(G::OPS), fn ($o) => ! in_array($o, self::ORDER, true) || in_array($type, ['whole', 'date', 'amount', 'percent'], true))));
        $ask = $type === 'yesno' ? [self::pick($all)] : (in_array($type, ['text', 'country'], true) ? array_slice($all, 1) : array_slice($all, 1, -1));
        $values = in_array($op, ['known', 'missing'], true) ? [] : (in_array($op, ['in', 'not_in'], true) ? array_values(array_unique([self::pick($ask), self::pick($ask)])) : [self::pick($ask)]);

        return ['test' => ['input' => $k, 'of' => $many ? self::pick(['any', 'all']) : 'one', 'op' => $op, 'values' => $values] + ($type === 'amount' && $values !== [] ? ['unit' => 'KWD'] : [])];
    }

    /** @param list<string> $keys */
    private static function tree(array &$keys, int $depth, bool $once): array
    {
        $r = $depth === 0 ? 0 : mt_rand(0, 6);
        if ($r === 6) return ['not' => self::tree($keys, $depth - 1, $once)];
        if ($r >= 3 && count($keys) > 1) {
            $kids = [];
            for ($i = mt_rand(1, 3); $i > 0 && $keys !== []; $i--) $kids[] = self::tree($keys, $depth - 1, $once);

            return [self::pick(['all', 'any']) => $kids];
        }
        if ($keys === [] || mt_rand(0, 14) === 0) return ['always' => true];
        $at = mt_rand(0, count($keys) - 1);
        $k = $keys[$at];
        if ($once) array_splice($keys, $at, 1);

        return self::ask($k);
    }

    /** @param array<string, array{0: list<string>, 1: bool}> $world */
    private static function truth(array $n, array $world): bool
    {
        $x = reset($n);
        switch (key($n)) {
            case 'always': return true;
            case 'not': return ! self::truth($x, $world);
            case 'all': foreach ($x as $c) if (! self::truth($c, $world)) return false; return true;
            case 'any': foreach ($x as $c) if (self::truth($c, $world)) return true; return false;
        }
        [$has, $written] = $world[$x['input']];
        if ($x['op'] === 'known') return $written;
        if ($x['op'] === 'missing') return ! $written;
        $rank = array_flip(self::IN[$x['input']][2]);
        $yes = 0;
        foreach ($has as $v) {
            $by = array_map(fn ($o) => $rank[$v] - $rank[$o], $x['values']);
            if (['=' => $by[0] === 0, '!=' => $by[0] !== 0, '<' => $by[0] < 0, '<=' => $by[0] <= 0, '>' => $by[0] > 0, '>=' => $by[0] >= 0, 'in' => in_array(0, $by, true), 'not_in' => ! in_array(0, $by, true)][$x['op']]) $yes++;
        }

        return $x['of'] === 'any' ? $yes > 0 : $yes === count($has);
    }

    public function test_a_definite_answer_holds_in_every_possible_world(): void
    {
        mt_srand(3408);
        $in = self::inputs();
        $seen = ['yes' => 0, 'no' => 0, 'unknown' => 0];
        $worlds = 0;
        for ($i = 0; $i < 6000; $i++) {
            $once = $i % 2 === 0;
            $keys = array_keys(self::IN);
            shuffle($keys);
            $keys = array_slice($keys, 0, $once ? 3 : 2);
            $tree = self::tree($keys, 4, $once);
            $this->assertSame([], G::wrong($tree, $in), json_encode($tree, JSON_UNESCAPED_UNICODE));
            $held = $may = [];
            foreach (G::reads($tree) as $k) [$held[$k], $may[$k]] = self::know($k);
            $got = G::judge($tree, $in, $held);
            $seen[$got]++;
            $all = [[]];
            foreach ($may as $k => $some) $all = array_merge(...array_map(fn ($w) => array_map(fn ($s) => $w + [$k => $s], $some), $all));
            $said = [];
            foreach ($all as $w) {
                $worlds++;
                $said[self::truth($tree, $w) ? 'yes' : 'no'] = true;
                if (count($said) === 2) break;
            }
            $case = "#{$i} " . json_encode([$tree, $held], JSON_UNESCAPED_UNICODE);
            if ($got !== 'unknown') $this->assertSame([$got], array_keys($said), $case);
            elseif ($once) $this->assertCount(2, $said, 'الأحوالُ كلُّها على جوابٍ واحد وقيل لا نعرف: ' . $case);
        }
        fwrite(STDERR, "\n" . json_encode($seen) . " worlds={$worlds}\n");
        $this->assertGreaterThan(300, min($seen));
    }
}
