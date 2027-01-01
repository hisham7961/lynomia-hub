<?php

namespace App\Support\Law\Rules;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Rules/{RuleExpression,RuleEvaluator}.php
 *
 * لغةُ الشرط: شجرةٌ من عُقدٍ معدودة، لا شيفرةَ فيها ولا حساب. كلُّ عقدةٍ مفتاحٌ واحد:
 *
 *   ['all' => [عقدة، …]]  ['any' => [عقدة، …]]  ['not' => عقدة]  ['always' => true]
 *   ['test' => ['input' => اسم، 'of' => one|any|all، 'op' => من OPS، 'values' => [نصّ، …]، 'unit' => عملة]]
 *
 * والجوابُ نعم أو لا أو لا نعرف. وما لا نعرفه لا يصير «لا»: القائمةُ المفتوحة تُثبت وجوداً ولا تنفيه.
 */
final class RuleGrammar
{
    public const YES = 'yes';

    public const NO = 'no';

    public const UNKNOWN = 'unknown';

    private const NOT = [self::YES => self::NO, self::NO => self::YES, self::UNKNOWN => self::UNKNOWN];

    public const OPS = ['=' => 'يساوي', '!=' => 'لا يساوي', '>=' => 'لا يقلّ عن', '>' => 'أكبر من', '<=' => 'لا يزيد على', '<' => 'أصغر من', 'in' => 'واحدٌ من', 'not_in' => 'ليس من', 'known' => 'مكتوبٌ عندنا', 'missing' => 'ليس مكتوباً عندنا'];

    /** ما يُسأل به عن قائمة */
    public const OF = ['one' => '', 'any' => 'أيٌّ منها', 'all' => 'كلُّها'];

    private const NEEDS_ORDER = ['>=', '>', '<=', '<'];

    private const NO_VALUE = ['known', 'missing'];

    public const MAX_DEPTH = 12;

    public const MAX_NODES = 200;

    public const MAX_VALUES = 1000;

    /**
     * ما لا يصحّ فيها، كلُّه مرّةً واحدة. وما صحّ يُقيَّم بأمان
     *
     * @param  array<string, array{label: string, type: string, many: bool, unit?: ?string, choices?: array<string, string>}>  $inputs
     * @return list<string>
     */
    public static function wrong(mixed $node, array $inputs): array
    {
        $wrong = [];
        $count = 0;
        self::walk($node, $inputs, 1, $count, $wrong);

        return array_values(array_unique($wrong));
    }

    /** @param array<string, array<string, mixed>> $inputs @param list<string> $wrong */
    private static function walk(mixed $node, array $inputs, int $depth, int &$count, array &$wrong): void
    {
        if (++$count > self::MAX_NODES || $depth > self::MAX_DEPTH) {
            $wrong[] = 'الشرطُ أطولُ أو أعمقُ مما نقبل. اقسمه على قاعدتين.';

            return;
        }
        if (! is_array($node) || count($node) !== 1 || ! is_string($op = array_key_first($node))) {
            $wrong[] = 'في الشرط جزءٌ لا يُقرأ.';

            return;
        }
        $x = $node[$op];
        if ($op === 'all' || $op === 'any') {
            // فراغُ «الكلّ» صحيحٌ دائماً وفراغُ «أيٍّ» خطأٌ دائماً، ولم يكتب أحدٌ هذا قصداً
            if (! is_array($x) || ! array_is_list($x) || $x === []) $wrong[] = 'في الشرط مجموعةٌ فارغة.';
            else foreach ($x as $child) self::walk($child, $inputs, $depth + 1, $count, $wrong);
        } elseif ($op === 'not') self::walk($x, $inputs, $depth + 1, $count, $wrong);
        elseif ($op === 'always') {
            if ($x !== true) $wrong[] = 'في الشرط جزءٌ لا يُقرأ.';
        } elseif ($op === 'test' && is_array($x)) array_push($wrong, ...self::wrongTest($x, $inputs));
        else $wrong[] = 'في الشرط جزءٌ لا يُقرأ.';
    }

    /** @param array<array-key, mixed> $x @param array<string, array<string, mixed>> $inputs @return list<string> */
    private static function wrongTest(array $x, array $inputs): array
    {
        [$name, $op, $values, $unit] = [$x['input'] ?? null, $x['op'] ?? null, $x['values'] ?? [], $x['unit'] ?? null];
        $in = is_string($name) ? $inputs[$name] ?? null : null;
        if ($in === null || array_diff(array_keys($x), ['input', 'of', 'op', 'values', 'unit']) !== []) return ['يسأل الشرطُ عمّا لا نعرف كيف نجيبه.'];
        $of = '«' . $in['label'] . '»: ';
        if (! is_string($op) || ! isset(self::OPS[$op])) return [$of . 'اختر المقارنة.'];
        if (! is_array($values) || ! array_is_list($values)) return [$of . 'القيمةُ لا تُقرأ.'];
        if (! in_array($x['of'] ?? null, $in['many'] ? ['any', 'all'] : ['one'], true) && ! in_array($op, self::NO_VALUE, true)) return [$of . ($in['many'] ? 'قائمة، فاختر «أيٌّ منها» أو «كلُّها».' : 'قيمةٌ واحدة لا قائمة.')];
        if (in_array($op, self::NO_VALUE, true)) return $values === [] ? [] : [$of . 'لا قيمةَ مع «' . self::OPS[$op] . '».'];
        if (in_array($op, self::NEEDS_ORDER, true) && ! in_array($in['type'], RuleValue::ORDERED, true)) return [$of . 'لا يُقال فيها أكبرُ وأصغر.'];
        if ($values === [] || count($values) > (str_contains($op, 'in') ? self::MAX_VALUES : 1)) return [$of . ($values === [] ? 'اكتب القيمة.' : 'قيمةٌ واحدةٌ لهذه المقارنة.')];
        foreach ($values as $v) if (! is_string($v) || RuleValue::read($in['type'], $v, $in['choices'] ?? []) !== $v) return [$of . 'القيمةُ ليست ' . (RuleValue::TYPES[$in['type']] ?? '') . ' تُقرأ.'];
        if ($in['type'] === 'amount' && (! is_string($unit) || preg_match('/^[A-Z]{3}$/D', $unit) !== 1)) return [$of . 'اكتب عملةَ المبلغ.'];
        if ($in['type'] === 'amount' && ($in['unit'] ?? null) !== null && $in['unit'] !== $unit) return [$of . 'عملتُها غيرُ عملةِ ما يُسأل عنه.'];

        return [];
    }

    /** ما يسأل عنه الشرط @return list<string> */
    public static function reads(mixed $node): array
    {
        if (! is_array($node)) return [];
        $out = isset($node['test']['input']) ? [(string) $node['test']['input']] : [];
        foreach (['all', 'any'] as $k) foreach ((array) ($node[$k] ?? []) as $child) array_push($out, ...self::reads($child));
        if (isset($node['not'])) array_push($out, ...self::reads($node['not']));
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * الحكمُ وأثرُه: كلُّ سؤالٍ وجوابُه
     *
     * @param  array<string, array{type: string, ...}>  $inputs
     * @param  array<string, Held>  $held
     * @param  list<array{test: array<array-key, mixed>, answer: string}>  $trace
     */
    public static function judge(mixed $node, array $inputs, array $held, array &$trace = []): string
    {
        $op = is_array($node) ? array_key_first($node) : null;
        $x = is_array($node) ? $node[$op] : null;
        if ($op === 'always') return self::YES;
        if ($op === 'not') return self::NOT[self::judge($x, $inputs, $held, $trace)];
        if ($op === 'test') {
            $answer = self::test((array) $x, $inputs[$x['input']] ?? null, $held[$x['input']] ?? null);
            $trace[] = ['test' => (array) $x, 'answer' => $answer];

            return $answer;
        }
        // تُسأل كلُّها ولو عُرف الجواب، فيُقرأ الأثرُ كاملاً
        $said = [];
        foreach ((array) $x as $child) $said[] = self::judge($child, $inputs, $held, $trace);

        return self::together($said, $op === 'any');
    }

    /** @param list<string> $said */
    private static function together(array $said, bool $any): string
    {
        $wins = $any ? self::YES : self::NO;

        return match (true) {
            in_array($wins, $said, true) => $wins,
            $said === [] || in_array(self::UNKNOWN, $said, true) => self::UNKNOWN,
            default => $any ? self::NO : self::YES,
        };
    }

    /** @param array<array-key, mixed> $t @param ?array<string, mixed> $in */
    private static function test(array $t, ?array $in, ?Held $h): string
    {
        if ($in === null || $h === null || in_array($h->state, [Held::HIDDEN, Held::UNCLEAR], true)) return self::UNKNOWN;
        if ($t['op'] === 'known') return self::written($in, $h);
        if ($t['op'] === 'missing') return self::NOT[self::written($in, $h)];
        if ($h->state !== Held::HELD || $in['type'] === 'amount' && $h->unit !== ($t['unit'] ?? null)) return self::UNKNOWN;
        $each = array_map(fn (?string $v) => $v === null ? self::UNKNOWN : (self::holds($in['type'], $v, (string) $t['op'], $t['values']) ? self::YES : self::NO), array_map(fn (?string $v) => self::typed($in, $v), $h->values));
        // وما لم يُكتب من القائمة المفتوحة عضوٌ لا تُعرف قيمتُه
        if (! $h->closed) $each[] = self::UNKNOWN;
        // «كلُّها» في قائمةٍ فارغة ليس جواباً كتبه أحد
        if ($each === []) return $t['of'] === 'any' ? self::NO : self::UNKNOWN;

        return self::together($each, $t['of'] === 'any');
    }

    /**
     * أمكتوبٌ هو؟ «نعم» لما كُتب كلُّه وعُرف أنه كلُّه. وما كُتب بعضُه، أو مبلغٌ بلا عملة، ليس مكتوباً ولا غيرَ مكتوب
     *
     * @param  array<string, mixed>  $in
     */
    private static function written(array $in, Held $h): string
    {
        if ($h->state !== Held::HELD) return self::NO;
        $whole = $h->closed && ! in_array(null, array_map(fn (?string $v) => self::typed($in, $v), $h->values), true) && ($in['type'] !== 'amount' || $h->unit !== null);

        return $whole ? self::YES : self::UNKNOWN;
    }

    /** ما كُتب بغير نوعه لا يُقارَن @param array<string, mixed> $in */
    private static function typed(array $in, ?string $v): ?string
    {
        return $v === null ? null : RuleValue::read((string) $in['type'], $v, $in['choices'] ?? []);
    }

    /** @param list<string> $values */
    private static function holds(string $type, string $v, string $op, array $values): bool
    {
        if ($op === 'in' || $op === 'not_in') return (array_filter($values, fn (string $x) => RuleValue::compare($type, $v, $x) === 0) !== []) === ($op === 'in');
        $c = RuleValue::compare($type, $v, $values[0]);

        return match ($op) {
            '=' => $c === 0, '!=' => $c !== 0, '>' => $c > 0, '>=' => $c >= 0, '<' => $c < 0, '<=' => $c <= 0,
            default => throw new \LogicException('مقارنةٌ غيرُ معروفة'),
        };
    }

    /** بصمةٌ لا يغيّرها ترتيبُ المفاتيح: عمودُ JSON في MySQL يعيد ترتيبَها */
    public static function digest(mixed $x): string
    {
        return hash('sha256', (string) json_encode(self::ordered($x), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private static function ordered(mixed $x): mixed
    {
        if (! is_array($x)) return $x;
        $x = array_map(self::ordered(...), $x);
        if (! array_is_list($x)) ksort($x);

        return $x;
    }
}
