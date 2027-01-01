<?php

namespace App\Support\Law\Rules;

use App\Models\LegalEntityFact;

/** الأصل: premier-dash bcbd06372 backend/app/Domain/Legal/Rules/{RuleWords,OutcomeWords}.php — القاعدةُ وحكمُها بكلامٍ يُقرأ */
final class RuleWords
{
    /** «ملتزم» ليست منها: القاعدةُ تقول ما ينطبق، لا أن الشركةَ أدّته */
    public const ANSWERS = ['yes' => 'تنطبق', 'no' => 'لا تنطبق', 'unknown' => 'لا نعرف', 'hidden' => 'تُحسب بما لا يظهر لحسابك'];

    public const DISCLAIMER = 'حُسب من قاعدةٍ راجعها مؤهَّلٌ واعتمدها شخصٌ ثانٍ، وممّا هو مكتوبٌ في الملف. ليس رأياً قانونياً، ولا يقول إن الشركة أدّت ما يلزمها.';

    /** @param array<string, array{label: string, type: string, many: bool, unit?: ?string, choices?: array<string, string>}> $inputs */
    public static function condition(mixed $node, array $inputs, bool $inside = false): string
    {
        $op = is_array($node) ? array_key_first($node) : null;
        $x = is_array($node) ? $node[$op] : null;

        return match (true) {
            $op === 'always' => 'تنطبق على كلِّ كيانٍ مسجَّلٍ في هذه الدولة',
            $op === 'not' => 'ليس صحيحاً أن (' . self::condition($x, $inputs) . ')',
            $op === 'test' && is_array($x) => self::test($x, $inputs[$x['input'] ?? ''] ?? null),
            $op === 'all' || $op === 'any' => self::joined(array_map(fn ($c) => self::condition($c, $inputs, true), (array) $x), $op === 'any' ? '، أو ' : '، و', $inside && $op === 'any'),
            default => 'لا شرطَ مكتوب',
        };
    }

    /** الحالاتُ التي تنطبق فيها، كلٌّ في سطر @param array<string, array<string, mixed>> $inputs @return list<string> */
    public static function ways(mixed $node, array $inputs): array
    {
        $any = is_array($node) && isset($node['any']) ? $node['any'] : [$node];

        return array_values(array_map(fn ($n) => self::condition($n, $inputs), $any));
    }

    /** @param array<array-key, mixed> $t @param ?array<string, mixed> $in */
    public static function test(array $t, ?array $in): string
    {
        if ($in === null) return 'سؤالٌ لا يُعرف';
        $values = array_map(fn (string $v) => RuleValue::say($in['type'], $v, $t['unit'] ?? null, $in['choices'] ?? []), $t['values'] ?? []);
        $who = trim((in_array($t['op'], ['known', 'missing'], true) ? '' : RuleGrammar::OF[$t['of'] ?? 'one']) . ' «' . $in['label'] . '»');

        return trim($who . ' ' . RuleGrammar::OPS[$t['op']] . ' ' . implode(' أو ', $values));
    }

    /** ما استُند إليه في جوابٍ واحد @param array<string, mixed> $in */
    public static function held(Held $h, array $in): string
    {
        if ($h->state !== Held::HELD) return (string) $h->why;
        if ($h->values === []) return 'ليس له شيءٌ منها';
        $values = array_map(fn (?string $v) => $v === null ? 'لم تُكتب قيمتُه' : RuleValue::say($in['type'], $v, $h->unit, $in['choices'] ?? []), $h->values);

        return implode('، ', array_unique($values)) . ($h->closed ? '' : '. وقد يكون غيرُها لم يُكتب');
    }

    /** @param list<string> $grades */
    public static function grade(array $grades): string
    {
        $say = ['said' => 'كُتبت الآن', 'file' => 'من هوية الكيان'] + LegalEntityFact::GRADES;

        return implode('، ', array_map(fn (string $g) => $say[$g] ?? $g, $grades));
    }

    /** @param list<string> $parts */
    private static function joined(array $parts, string $by, bool $wrap): string
    {
        $s = implode($by, $parts);

        return $wrap && count($parts) > 1 ? "({$s})" : $s;
    }
}
