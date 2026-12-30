<?php

namespace App\Support\Ai\Privacy;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Privacy/Minimiser.php (scrubContacts)
 *
 * الهاتفُ والبريدُ والآيبان والهوية في نصٍّ كتبه إنسان. الأصلُ يعدّ كلَّ ثمانِ خاناتٍ هاتفاً، فيحذف مبلغاً كُتب
 * بلا فواصل. وهنا يلزم دليل: مفتاحُ دولة أو صفرٌ في أوّله، أو كلمةٌ قبله تقول ما هو، أو تقسيمُ أرقامِ الهاتف.
 */
final class ContactDetails
{
    private const DIGIT = '0-9٠-٩۰-۹';

    private const EMAIL = '/[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}/u';

    private const IBAN = '/(?<![A-Za-z0-9])[A-Z]{2}\d{2}(?: ?[A-Z0-9]{4}){2,7}(?: ?[A-Z0-9]{1,3})?(?![A-Za-z0-9])/u';

    private const RUN = '/(?:\+|\(\+?)?[' . self::DIGIT . '][' . self::DIGIT . ' \-()]{6,22}[' . self::DIGIT . ']/u';

    /** ما يقول إن الرقم بعده لشخص */
    private const SAYS_SO = '/(?:هاتف|جوال|موبايل|محمول|واتس|تلفون|رقمه|رقمها|هوي|اقام|إقام|جواز|مدني|phone|mobile|whats|tel|passport|civil|iqama)[^' . self::DIGIT . '\n]{0,16}$/iu';

    /** @return list<array{0: string, 1: int}> كلُّ واحدٍ وموضعُه بالبايت، بترتيب ورودها */
    public static function in(string $text): array
    {
        $text = mb_scrub($text, 'UTF-8');
        $found = [];
        foreach ([self::EMAIL, self::IBAN] as $re) {
            preg_match_all($re, $text, $m, PREG_OFFSET_CAPTURE);
            foreach ($m[0] as [$v, $at]) if ($re === self::EMAIL || preg_match_all('/\d/', $v) >= 8) $found[$at] = $v;
        }
        preg_match_all(self::RUN, $text, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$v, $at]) {
            foreach ($found as $from => $other) if ($at >= $from && $at < $from + strlen($other)) continue 2;
            if (self::isPersonal($v, substr($text, 0, $at), substr($text, $at + strlen($v), 2))) $found[$at] = $v;
        }
        ksort($found);

        return array_map(null, array_values($found), array_keys($found));
    }

    private static function isPersonal(string $run, string $before, string $after): bool
    {
        $latin = strtr($run, array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩', '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'],
            [...range(0, 9), ...range(0, 9)]));
        $digits = (string) preg_replace('/\D/', '', $latin);
        if (strlen($digits) < 8 || strlen($digits) > 15) return false;

        // تاريخ، أو جزءٌ من مرجعٍ (SO-00012345، #12345678) أو من معرّف (12345678-90ab)، أو من مبلغٍ بفواصله
        if (preg_match('/^\d{4}-\d{2}-\d{2}|^\d{1,2}-\d{1,2}-\d{4}/', $latin) === 1) return false;
        if (preg_match('/(?:[\p{L}#]|[\p{L}\p{N}][-\/_.,])$/u', $before) === 1 || preg_match('/^(?:[.,][' . self::DIGIT . ']|[-_]?[A-Za-z])/u', $after) === 1) return false;

        if (preg_match('/^[+(]|^0/', $latin) === 1 && strlen($digits) >= 9) return true;
        if (preg_match(self::SAYS_SO, $before) === 1) return true;

        // «2222 3333» و«965-2222-3333» هاتف، و«12 500 000» مبلغ
        $groups = preg_split('/[ \-()]+/', trim($latin, ' -()')) ?: [];

        return count($groups) > 1 && min(array_map('strlen', $groups)) >= 2 && array_filter(array_slice($groups, 1), fn (string $g) => strlen($g) !== 3) !== [];
    }
}
