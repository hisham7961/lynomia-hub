<?php

namespace App\Support\Law\Terms;

use App\Models\Attachment;
use App\Support\Ai\Sources\DocumentText;
use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Terms/Reading/{Passaged,Numbers,Place}.php
 *
 * المقطعُ المستشهدُ به: أهو في الملفّ، وأفيه ما كُتب عنه من أرقام؟
 */
final class Passage
{
    public const LEAST = 12;

    public const MOST = 2000;

    public static function tidy(string $quote): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $quote));
    }

    /** true وُجد حرفاً · false قُرئ الملفُّ كلُّه ولم يوجد · null لا يُقرأ نصُّه كلُّه (صورٌ أو ورقةٌ سريةٌ لا تُستخرج) */
    public static function isIn(Attachment $a, string $quote): ?bool
    {
        $r = DocumentText::extract($a);
        if ($r['status'] !== 'ok' || trim($r['text']) === '') return null;
        if (str_contains(self::tidy($r['text']), self::tidy($quote))) return true;

        return $r['more'] || $r['unread'] !== [] ? null : false;
    }

    /**
     * ما كُتب في البند وليس رقمُه في المقطع. يُقال لمن يتحقّق ولا يمنع: قد يقول العقدُ «ثلث القيمة».
     *
     * @return list<'amount'|'days'|'due_on'>
     */
    public static function lacks(string $quote, ?string $amount, ?int $days, ?string $due): array
    {
        // ١٢٬٥٠٠٫٥٠٠ و12,500.500 رقمٌ واحد
        $plain = str_replace('٫', '.', (string) preg_replace('/(?<=\d)[,٬،](?=\d{3}(?!\d))/u', '', Digits::latin($quote)));
        preg_match_all('/\d+(?:\.\d+)?/', $plain, $m);
        $has = function (string $n) use ($m): bool {
            foreach ($m[0] as $x) if (strlen($x) <= 24 && BigDecimal::of($x)->isEqualTo($n)) return true;

            return false;
        };
        $out = [];
        if ($amount !== null && ! $has($amount)) $out[] = 'amount';
        if ($days !== null && ! $has((string) $days)) $out[] = 'days';
        // اليومُ والسنة؛ والشهرُ قد يُكتب اسماً. و«2027.03.01» تُقرأ كسراً، فيُسأل عن خاناتها
        if ($due !== null) {
            preg_match_all('/\d+/', $plain, $d);
            $n = array_map('intval', array_filter($d[0], fn (string $x) => strlen($x) <= 4));
            if (! in_array((int) substr($due, 0, 4), $n, true) || ! in_array((int) substr($due, 8, 2), $n, true)) $out[] = 'due_on';
        }

        return $out;
    }
}
