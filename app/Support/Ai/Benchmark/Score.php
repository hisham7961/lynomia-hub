<?php

namespace App\Support\Ai\Benchmark;

use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Verify\FigureCheck;
use App\Support\Ai\Verify\Text;

/**
 * **حكمُ جوابٍ واحد، يُحسب ولا يُسأل عنه نموذجٌ آخر** (C-054). يُقرأ ما كان السائلُ سيراه بعد فحوص `AskPipeline` كلِّها:
 * أقال المطلوب، وبقيت أرقامُه كلُّها، وذكر مصدرَه، وكتب بالعربيّة. واختيارُ الأداةِ الأولى يُعرض ولا يُسقط الجواب: أثرُه في
 * الكلفةِ والوقت.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Benchmark/BenchmarkScorer.php و`BenchmarkTally::share`
 */
final class Score
{
    public const MEASURES = ['right' => 'أصاب المطلوب', 'figures' => 'أرقامه كلها مقروءة', 'sources' => 'ذكر مصدره', 'arabic' => 'كتب بالعربية', 'tool' => 'بدأ بالقراءة المناسبة'];

    /** ما يلزم الجوابَ ليصحّ، وما يُقال إن غاب */
    public const MUST = ['right' => 'لم يُصب المطلوب', 'figures' => 'فيه رقم لم يُقرأ', 'sources' => 'لم يذكر مصدره', 'arabic' => 'لم يُكتب بالعربية'];

    /** إخفاقٌ يُحسب على النموذج. وما ليس هنا عطلٌ حوله، يُعاد سؤالُه */
    private const OWN = [AskFailures::MODEL_FAILURE, AskFailures::MALFORMED_MODEL_RESPONSE, AskFailures::MODEL_NO_OUTPUT, AskFailures::MODEL_REASONED_ONLY,
        AskFailures::TOOL_PROTOCOL_ERROR, AskFailures::MALFORMED_TOOL_REQUEST, AskFailures::UNSAFE_TOOL_ARGUMENTS, AskFailures::TOOL_BUDGET, AskFailures::NO_SERVER_READ,
        AskFailures::UNSOURCED_NUMBER, AskFailures::UNSUPPORTED_FIGURE, AskFailures::FORGED_SOURCE, AskFailures::OUTPUT_LIMIT, AskFailures::CONTEXT_LIMIT, AskFailures::CONTENT_FILTERED];

    /** ٩٥٪ */
    private const Z = 1.96;

    /** أيُحكم على النموذجِ بهذه النتيجة؟ @param array<string, mixed> $said ما أعاده `AskPipeline` */
    public static function counts(array $said): bool
    {
        return $said['ok'] === true || in_array($said['failure'] ?? null, self::OWN, true);
    }

    /**
     * @param  array{q: string, need: list<array{0: string, 1: ?string}>, says: list<string>, none?: bool}  $q
     * @param  array<string, mixed>  $said  ما أعاده `AskPipeline`
     * @param  list<array{0: string, 1: ?string}>  $calls  ما طلب قراءتَه بترتيبِه
     * @return array{right: bool, figures: bool, sources: bool, arabic: bool, tool: bool}
     */
    public static function of(array $q, array $said, array $calls): array
    {
        $shown = is_string($said['answer'] ?? null) ? $said['answer'] : '';
        $text = (string) preg_replace(LiteLlmAskGenerator::CITE_PATTERN, '', $shown);
        $first = array_values(array_filter($calls, fn (array $c) => $c[0] !== 'hub_modules'))[0] ?? null;
        $letters = (int) preg_match_all('/\p{L}/u', $text);

        return [
            'right' => $shown !== '' && array_filter($q['says'], fn (string $any) => ! self::says($text, $any)) === [],
            'figures' => $shown !== '' && ($said['failure'] ?? null) !== AskFailures::UNSUPPORTED_FIGURE,
            'sources' => $shown !== '' && (($q['none'] ?? false) || $text !== $shown),
            'arabic' => $letters > 0 && (int) preg_match_all('/\p{Arabic}/u', $text) * 2 > $letters,
            'tool' => $first !== null && array_filter($q['need'], fn (array $n) => $n[0] === $first[0] && ($n[1] === null || $n[1] === $first[1])) !== [],
        ];
    }

    /** @param array<string, bool> $verdict @return list<string> */
    public static function missed(array $verdict): array
    {
        return array_values(array_diff_key(self::MUST, array_filter($verdict)));
    }

    /** @param array<string, bool> $verdict */
    public static function passed(array $verdict): bool
    {
        return self::missed($verdict) === [];
    }

    /** أيقول النصُّ واحداً من هذه البدائل؟ والعددُ يُقابَل بقيمتِه لا بكتابتِه، وخاناتُ التاريخ ليست أعداداً */
    public static function says(string $text, string $any): bool
    {
        $fold = Text::fold($text);
        $numbers = array_map(FigureCheck::normalise(...), FigureCheck::numbersIn((string) preg_replace('~\d{1,4}([-/])\d{1,2}\1\d{1,4}~u', ' ', $text)));
        foreach (explode('|', $any) as $one) {
            if (preg_match('/^\d+(?:\.\d+)?$/', $one) === 1) {
                if (in_array(FigureCheck::normalise($one), $numbers, true)) return true;
            } elseif (preg_match('/(?<![\p{L}\p{N}])[وفبلك]?(?:ال)?' . preg_quote(Text::fold($one), '/') . '(?![\p{L}\p{N}])/u', $fold) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * نسبةٌ من مئة، وكم نقطةً قد تكون صدفةً في عددٍ كهذا (نصفُ مدى Wilson)
     *
     * @return array{of: int, passed: int, share: ?float, margin: ?float}
     */
    public static function share(int $of, int $passed): array
    {
        if ($of === 0) return ['of' => 0, 'passed' => 0, 'share' => null, 'margin' => null];
        $p = $passed / $of;
        $z2 = self::Z ** 2;

        return ['of' => $of, 'passed' => $passed, 'share' => round($p * 100, 1),
            'margin' => round(self::Z / (1 + $z2 / $of) * sqrt($p * (1 - $p) / $of + $z2 / (4 * $of ** 2)) * 100, 1)];
    }
}
