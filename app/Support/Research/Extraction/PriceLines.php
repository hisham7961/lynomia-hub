<?php

namespace App\Support\Research\Extraction;

use App\Support\Platform\Digits;
use Brick\Math\BigDecimal;

/**
 * أسعارُ صفحةٍ كما تقولها لزائرها، **بلا نموذج**: كلُّ سعرٍ مع سطره من نصِّ الصفحة حرفاً بحرف. وما تقوله بياناتُها المخفيّة
 * (JSON-LD) يعطي الاسمَ والعملةَ، ولا يُؤخذ إلا إن كان مبلغُه في سطرٍ يراه الزائر. وما لا يُعرف لأيِّ شيءٍ هو يُعدّ ولا يُخمَّن.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/Extraction/{Extractor,Prices}.php
 */
final class PriceLines
{
    private const MOST = 60;

    private const PASSAGE = 600;

    /** ما يعيّن العملةَ بيقين. و«دينار» و«ريال» و«$» وحدَها عملاتُ بلادٍ كثيرة، فتُترك لمن يقبل السعر */
    private const SURE = ['KWD' => 'د\.?\s?ك\.?|دينار كويتي|KWD|KD', 'SAR' => 'ر\.?\s?س\.?|ريال سعودي|SAR|SR', 'AED' => 'د\.?\s?إ\.?|درهم إماراتي|AED', 'QAR' => 'ر\.?\s?ق\.?|ريال قطري|QAR', 'BHD' => 'د\.?\s?ب\.?|دينار بحريني|BHD', 'OMR' => 'ر\.?\s?ع\.?|ريال عماني|OMR',
        'EGP' => 'ج\.?\s?م\.?|جنيه مصري|EGP', 'JOD' => 'دينار أردني|JOD', 'USD' => 'US\$|USD|دولار أمريكي|دولار', 'EUR' => '€|EUR|يورو', 'GBP' => '£|GBP'];

    private const UNSURE = 'دينار|ريال|درهم|جنيه|\$|﷼';

    private const NUMBER = '\d{1,3}(?:[,٬]\d{3})+(?:[.٫]\d{1,3})?|\d{1,9}(?:[.٫]\d{1,3})?';

    /** @return array{prices: list<array{name: string, amount: string, currency: ?string, passage: string}>, unsure: int} */
    public static function in(string $html, string $text): array
    {
        $lines = array_values(array_filter(array_map(static fn ($l) => trim((string) preg_replace(['/[\p{Cf}\p{Co}]+/u', '/\s+/u'], ['', ' '], $l)), explode("\n", $text)), static fn ($l) => $l !== '' && mb_strlen($l) <= self::PASSAGE));
        $found = [];
        $unsure = 0;
        $cur = implode('|', self::SURE) . '|' . self::UNSURE;
        $edge = ['(?<![\p{L}\p{N}.,٬٫])', '(?![\p{L}\p{N}])'];
        $re = "~{$edge[0]}(?:(?<n1>" . self::NUMBER . ")\s?(?<c1>{$cur}){$edge[1]}|(?<c2>{$cur})\s?(?<n2>" . self::NUMBER . ')(?![\p{L}\p{N}]|[.,٬٫]\d))~u';
        foreach ($lines as $at => $line) {
            $n = preg_match_all($re, Digits::latin($line), $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
            if ($n === 0 || $n === false) continue;
            // سعران في سطرٍ واحد: قبل الخصم وبعده، أو صنفان. لا يُختار أحدُهما
            $amount = $n === 1 ? self::amount((string) ($m[0]['n1'] ?? $m[0]['n2']), $currency = self::currency((string) ($m[0]['c1'] ?? $m[0]['c2']))) : null;
            $name = $amount === null ? '' : self::name(str_replace((string) $m[0][0], ' ', Digits::latin($line)), $at > 0 ? $lines[$at - 1] : '', $re);
            if ($amount === null || $name === '') { $unsure++; continue; }
            $found[$line . '|' . $amount] = ['name' => $name, 'amount' => $amount, 'currency' => $currency ?? null, 'passage' => $line];
        }
        // ما تعلنه الصفحةُ في بياناتها: اسمٌ أدقُّ وعملةٌ مؤكدة، لسعرٍ يراه الزائرُ في سطرٍ واحدٍ منها
        foreach (self::declared($html) as $d) {
            $same = array_filter($found, static fn ($f) => BigDecimal::of($f['amount'])->isEqualTo($d['amount']) && ($f['currency'] === null || $f['currency'] === $d['currency']));
            if (count($same) === 1) $found[array_key_first($same)] = ['name' => $d['name'], 'currency' => $d['currency']] + $found[array_key_first($same)];
        }

        return ['prices' => array_slice(array_values($found), 0, self::MOST), 'unsure' => $unsure + max(0, count($found) - self::MOST)];
    }

    /** أيقول هذا النصُّ هذا الكلامَ حرفاً بحرف؟ تُطوى المسافاتُ وحدَها */
    public static function says(string $text, string $passage): bool
    {
        $flat = static fn (string $s) => trim((string) preg_replace(['/[\p{Cf}\p{Co}]+/u', '/\s+/u'], ['', ' '], $s));

        return $flat($passage) !== '' && str_contains($flat($text), $flat($passage));
    }

    /** أفي هذا الكلام هذا الرقم؟ */
    public static function names(string $passage, string $number): bool
    {
        preg_match_all('~(?<![\d.,٬٫])(?:' . self::NUMBER . ')(?!\d|[.,٬٫]\d)~u', Digits::latin($passage), $m);
        foreach ($m[0] as $n) if (BigDecimal::of(strtr($n, [',' => '', '٬' => '', '٫' => '.']))->isEqualTo($number)) return true;

        return false;
    }

    /** أسعرُ شهرٍ أم سنةٍ أم مرّة؟ */
    public static function period(string $passage): string
    {
        return match (true) {
            preg_match('~شهري|/\s?شهر|في الشهر|لكل شهر|per month|monthly|/\s?mo\b~iu', $passage) === 1 => 'month',
            preg_match('~سنوي|/\s?سنة|في السنة|لكل سنة|per year|yearly|annually|/\s?yr\b~iu', $passage) === 1 => 'year',
            default => 'once',
        };
    }

    private static function currency(string $word): ?string
    {
        foreach (self::SURE as $code => $as) if (preg_match("~^(?:{$as})$~u", $word)) return $code;

        return null;
    }

    private static function amount(string $n, ?string $currency): ?string
    {
        $n = strtr($n, [',' => '', '٬' => '', '٫' => '.']);
        $a = BigDecimal::of($n);
        // «1.200 ر.س»: ألفٌ ومئتان أم واحدٌ وخُمس؟ لا يُقال إلا حيث للعملة ثلاثُ خانات
        if (preg_match('/\.\d{3}$/', $n) && ! in_array($currency, ['KWD', 'BHD', 'OMR', 'JOD'], true)) return null;

        return $a->isZero() ? null : (string) $a->toScale(3);
    }

    private static function name(string $rest, string $above, string $price): string
    {
        $clean = static fn (string $s) => trim((string) preg_replace(['/\s+/u', '~[\s/]*(?:شهرياً?|سنوياً?|في الشهر|في السنة|لكل شهر|لكل سنة|per month|per year|monthly|yearly)$~iu', '/^(?:السعر|سعر|price|from|only|فقط|يبدأ من|من)\b[\s:：-]*/iu', '/[\s:：|·•،,\-–—\/()]+$/u', '/^[\s:：|·•،,\-–—\/()]+/u'], [' ', '', '', '', ''], trim($s)));
        $is = static fn (string $s) => preg_match_all('/\p{L}/u', $s) >= 3 && ! preg_match('~^(?:/|في|لكل|per|a)?\s*(?:شهرياً?|سنوياً?|الشهر|السنة|شهر|سنة|month|year|monthly|yearly|mo|yr)$~iu', $s);
        $rest = $clean($rest);
        if ($is($rest)) return mb_substr($rest, 0, 200);
        $above = $clean($above);

        return $is($above) && ! preg_match($price, Digits::latin($above)) && mb_strlen($above) <= 120 ? $above : '';
    }

    /** @return list<array{name: string, amount: string, currency: string}> */
    private static function declared(string $html): array
    {
        $out = [];
        preg_match_all('~<script[^>]+application/ld\+json[^>]*>(.*?)</script>~is', $html, $m);
        foreach (array_slice($m[1], 0, 20) as $json) {
            $walk = static function (mixed $x, string $name) use (&$walk, &$out): void {
                if (! is_array($x) || count($out) >= 200) return;
                $mine = is_string($x['name'] ?? null) ? trim(html_entity_decode(strip_tags($x['name']), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
                $name = $mine !== '' && ! in_array('Offer', (array) ($x['@type'] ?? []), true) ? $mine : ($name !== '' ? $name : $mine);
                $price = $x['price'] ?? null;
                $c = strtoupper(is_string($x['priceCurrency'] ?? null) ? $x['priceCurrency'] : '');
                if ($name !== '' && isset(self::SURE[$c]) && (is_string($price) || is_int($price) || is_float($price)) && preg_match('/^\d{1,12}(\.\d{1,3})?$/', $p = trim((string) $price)) && ! BigDecimal::of($p)->isZero()) $out[] = ['name' => mb_substr($name, 0, 200), 'amount' => $p, 'currency' => $c];
                foreach ($x as $k => $y) if (is_array($y)) $walk($y, $name);
            };
            $walk(json_decode(trim($json), true, 24), '');
        }

        return $out;
    }
}
