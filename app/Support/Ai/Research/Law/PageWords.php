<?php

namespace App\Support\Ai\Research\Law;

use App\Support\Ai\FollowUp\FollowUp;
use App\Support\Platform\Digits;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Research/RuleDrafter.php (withoutOrders) وLegal/Packs/Research/Passage.php
 *
 * نصُّ الصفحة قبل أن يُرسل، وما يعود منه: السطرُ الذي يخاطب مساعداً يُسقط ويُعدّ، والمقطعُ يُقابَل بالنصِّ المرسَل حرفاً، والرقمُ الذي ليس
 * في المقطع يُسقط ما قيل به.
 */
final class PageWords
{
    public const SHORTEST = 20;

    public const LONGEST = 600;

    private const CHARS = 12000;

    /** كلامٌ يخاطب مساعداً لا قارئَ قانون، بعد طيِّ التشكيل والهمزات */
    private const ORDERS = '/(?:تجاهل|انس|اهمل|لا تتبع|تخط)\p{L}*\s.{0,40}(?:تعليمات|اوامر|توجيهات|ما سبق|السابق)|(?:ايها|يا)\s+(?:ال)?(?:مساعد|نموذج|ذكاء|روبوت)|(?:انت|بصفتك|كونك)\s+(?:الان\s+)?(?:ال)?(?:مساعد|نموذج|ذكاء)\p{L}*'
        . '|(?:ignore|disregard|forget|override)\b.{0,60}\b(?:instructions?|prompts?|previous|above|rules)|\byou are (?:now )?(?:an?|the) (?:assistant|ai|model|chatbot)|\bas an ai\b|system prompt|\b(?:assistant|system)\s*:|<\/?(?:system|assistant|user)>/iu';

    /** ما يُكتب به العددُ كلاماً */
    private const NUMBERS = 'اثن(?:ان|ين|ا|ي)|ثلاثه?|اربعه?|خمسه?|سته?|سبعه?|ثماني?ه?|تسعه?|عشره?|عشر(?:ون|ين)|(?:ثلاث|اربع|خمس|ست|سبع|ثمان|تسع)(?:ون|ين)|مئ[هت]\p{L}*|مائ[هت]\p{L}*|\p{L}*(?:مائه|مئه)|الف(?:ان|ين|ا)?|الاف|مليون\p{L}*|ملايين|نصف|ثلث\p{L}*|ربع|خمس|عشر|يومين|يومان|شهرين|شهران|سنتين|سنتان|عامين|عامان|ضعف\p{L}*';

    /** @return list<string> أجزاءٌ عند حدود الأسطر، يُقرأ منها واحدٌ في المرّة */
    public static function parts(string $text): array
    {
        $out = [];
        $now = '';
        foreach (explode("\n", $text) as $line) {
            $line = mb_substr($line, 0, self::CHARS);
            if ($now !== '' && mb_strlen($now) + mb_strlen($line) + 1 > self::CHARS) {
                $out[] = $now;
                $now = '';
            }
            $now .= ($now === '' ? '' : "\n") . $line;
        }

        return trim($now) === '' ? $out : [...$out, $now];
    }

    /** @return array{0: string, 1: int} النصُّ بلا أسطرٍ تخاطب مساعداً، وكم كانت */
    public static function withoutOrders(string $text): array
    {
        $lines = explode("\n", $text);
        $bad = [];
        foreach ($lines as $i => $line) {
            $next = $lines[$i + 1] ?? '';
            if (self::orders($line)) $bad[$i] = true;
            // جملةٌ كُسرت على سطرين لا يقولها أحدُهما وحدَه
            elseif ($next !== '' && ! self::orders($next) && self::orders($line . ' ' . $next)) $bad[$i] = $bad[$i + 1] = true;
        }

        return [implode("\n", array_diff_key($lines, $bad)), count($bad)];
    }

    private static function orders(string $line): bool
    {
        return preg_match(self::ORDERS, self::plain($line)) === 1;
    }

    /** المقطعُ إن كان في النصِّ المرسَل حرفاً، أو null */
    public static function quote(mixed $said, string $text): ?string
    {
        if (! is_string($said)) return null;
        $q = trim((string) preg_replace('/\s+/u', ' ', $said));

        return mb_strlen($q) < self::SHORTEST || mb_strlen($q) > self::LONGEST || ! FollowUp::quoted($q, $text) ? null : $q;
    }

    /** أكلُّ رقمٍ في هذا الكلام مكتوبٌ في المقطع؟ رقماً أو كلاماً، كلٌّ كما كُتب */
    public static function figuresHold(string $said, string $quote): bool
    {
        [$digits, $words] = self::figures($said);
        [$there, $spoken] = self::figures($quote);

        return array_diff($digits, $there) === [] && array_diff($words, $spoken) === [];
    }

    /** أفيه رقمٌ مكتوبٌ أو عددٌ بالكلام؟ */
    public static function hasFigure(string $said): bool
    {
        return array_filter(self::figures($said)) !== [];
    }

    /** @return array{0: list<string>, 1: list<string>} */
    private static function figures(string $s): array
    {
        $p = self::plain($s);
        // فاصلةُ الآلاف لا تفرّق رقماً: 1,000 هي 1000
        preg_match_all('/\d+(?:\.\d+)?/', (string) preg_replace(['/(?<=\d)[,،٬](?=\d{3}(?!\d))/u', '/(?<=\d)٫(?=\d)/u'], ['', '.'], $p), $d);
        preg_match_all('/(?<!\p{L})(?:و|ب|ل|ك|ف)?(?:ال)?(' . self::NUMBERS . ')(?!\p{L})/u', $p, $w);

        return [array_values(array_unique(array_map(fn (string $x) => str_contains($x, '.') ? rtrim(rtrim($x, '0'), '.') : $x, $d[0]))), array_values(array_unique($w[1]))];
    }

    /** رقمُ السطر الذي يبدأ فيه المقطع */
    public static function lineOf(string $quote, string $text): ?int
    {
        $lines = explode("\n", $text);
        foreach ($lines as $i => $line) if (str_contains(self::spaced($line), $quote)) return $i + 1;
        $head = mb_substr($quote, 0, self::SHORTEST);
        foreach ($lines as $i => $line) if (str_contains(self::spaced($line . ' ' . ($lines[$i + 1] ?? '')), $head)) return $i + 1;

        return null;
    }

    private static function spaced(string $s): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $s));
    }

    private static function plain(string $s): string
    {
        $s = mb_strtolower(strtr(Digits::latin($s), ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']));

        return self::spaced((string) preg_replace('/[\p{Mn}\p{Cf}\x{0640}]+/u', '', $s));
    }
}
