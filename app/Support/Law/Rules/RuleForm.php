<?php

namespace App\Support\Law\Rules;

use App\Models\LawRuleVersion;
use App\Support\Money\CurrencyCode;

/**
 * نموذجُ القاعدة: أسطرُ شرطٍ لكلٍّ منها رقمُ حالة. تنطبق القاعدةُ إن تحقّقت أسطرُ حالةٍ واحدةٍ كلُّها. ولا يرى كاتبُها الشجرةَ
 * التي تُحفظ. وما كُتب من غير هذا النموذج بشكلٍ لا يعرضه لا يُعدَّل منه، فلا يضيع منه شيء.
 */
final class RuleForm
{
    public const ROWS = 12;

    /** @param array<string, mixed> $in @return array{title: string, statement: string, expression: ?array<string, mixed>, inputs: array<string, array{label: string, type: string, unit?: ?string}>, outcome: array<string, mixed>, cites: list<array{source: string, article: string, quote: ?string}>, from: string, to: string} ما يأخذه `RuleDesk::write` */
    public static function content(array $in): array
    {
        $s = fn (mixed $x) => trim(hub_str($x));
        $asked = [];
        foreach (array_slice((array) ($in['asked'] ?? []), 0, RuleInputs::MAX_ASKED, true) as $n => $x) {
            $x = (array) $x;
            if ($s($x['label'] ?? null) === '' || (int) $n < 1 || (int) $n > RuleInputs::MAX_ASKED) continue;
            $type = isset(RuleValue::TYPES[$s($x['type'] ?? null)]) && $s($x['type']) !== 'choice' ? $s($x['type']) : 'text';
            $asked[RuleInputs::ASKED . (int) $n] = ['label' => (string) hub_fit($s($x['label']), 200), 'type' => $type] + ($type === 'amount' ? ['unit' => CurrencyCode::iso($s($x['unit'] ?? null)) ?: null] : []);
        }
        $all = RuleInputs::all($asked);
        $groups = [];
        foreach (array_slice((array) ($in['when'] ?? []), 0, self::ROWS) as $x) {
            $x = (array) $x;
            if (($name = $s($x['input'] ?? null)) === '') continue;
            $groups[max(1, (int) $s($x['group'] ?? null))][] = ['test' => self::test($name, $x, $all[$name] ?? null)];
        }
        ksort($groups);
        $ways = array_map(fn (array $g) => count($g) === 1 ? $g[0] : ['all' => $g], array_values($groups));
        $cites = [];
        foreach (array_slice((array) ($in['cites'] ?? []), 0, 10) as $x) {
            $x = (array) $x;
            if ($s($x['source'] ?? null) !== '') $cites[] = ['source' => $s($x['source']), 'article' => (string) hub_fit($s($x['article'] ?? null), 120), 'quote' => hub_fit($s($x['quote'] ?? null) ?: null, 2000)];
        }

        return ['title' => $s($in['title'] ?? null), 'statement' => $s($in['statement'] ?? null), 'inputs' => $asked, 'outcome' => (array) ($in['outcome'] ?? []), 'cites' => $cites, 'from' => $s($in['from'] ?? null), 'to' => $s($in['to'] ?? null),
            'expression' => ($in['always'] ?? null) ? ['always' => true] : ($ways === [] ? null : (count($ways) === 1 ? $ways[0] : ['any' => $ways]))];
    }

    /** @param array<string, mixed> $x @param ?array<string, mixed> $of @return array<string, mixed> */
    private static function test(string $name, array $x, ?array $of): array
    {
        $op = trim(hub_str($x['op'] ?? null));
        $typed = trim(hub_str($x['value'] ?? null));
        $values = in_array($op, ['known', 'missing'], true) || $typed === '' ? [] : (in_array($op, ['in', 'not_in'], true) ? self::split($typed) : [$typed]);
        // ما لا يُقرأ يبقى كما كُتب، فيقول الفحصُ أين الخطأ
        if ($of !== null) $values = array_map(fn (string $v) => RuleValue::read($of['type'], $v, $of['choices'] ?? []) ?? $v, $values);

        return ['input' => $name, 'op' => $op, 'values' => $values] + ($of !== null && ! in_array($op, ['known', 'missing'], true) ? ['of' => $of['many'] ? (hub_str($x['of'] ?? null) === 'all' ? 'all' : 'any') : 'one'] : [])
            + (($of['type'] ?? '') === 'amount' && $values !== [] ? ['unit' => (string) CurrencyCode::iso(trim(hub_str($x['unit'] ?? null)) ?: ($of['unit'] ?? ''))] : []);
    }

    /** @return list<string> */
    public static function split(string $typed): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[;؛\n]/u', $typed) ?: []), fn (string $x) => $x !== ''));
    }

    /**
     * الشرطُ المحفوظُ أسطراً، أو null لما لا يعرضه النموذج
     *
     * @return ?list<array{group: int, input: string, of: string, op: string, value: string, unit: string}>
     */
    public static function rows(LawRuleVersion $v): ?array
    {
        $e = $v->expression;
        if ($e === null || isset($e['always'])) return [];
        $inputs = RuleInputs::all($v->inputs);
        $rows = [];
        foreach ($e['any'] ?? [$e] as $i => $way) {
            foreach ($way['all'] ?? [$way] as $leaf) {
                if (! isset($leaf['test'])) return null;
                $t = $leaf['test'];
                $in = $inputs[$t['input']] ?? null;
                if ($in === null) return null;
                $rows[] = ['group' => $i + 1, 'input' => $t['input'], 'of' => $t['of'] ?? 'any', 'op' => $t['op'], 'unit' => $t['unit'] ?? '',
                    'value' => implode(' ؛ ', array_map(fn (string $x) => in_array($in['type'], ['country', 'choice', 'yesno'], true) ? RuleValue::say($in['type'], $x, null, $in['choices'] ?? []) : $x, $t['values'] ?? []))];
            }
        }

        return count($rows) > self::ROWS ? null : $rows;
    }
}
