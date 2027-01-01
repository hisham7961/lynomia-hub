<?php

namespace App\Support\Ai\Sources;

/**
 * ما يسمح به `robots.txt` لقارئنا (RFC 9309): المجموعةُ التي تسمّيه إن وُجدت وإلا مجموعةُ `*`، والأطولُ مطابقةً يغلب،
 * والسماحُ يغلب عند التساوي. وملفٌّ تعذّرت قراءتُه يحمل سببَه في `unread`، ومن يسأل يقرّر ما يفعل.
 *
 * الأصل: premier-dash bcbd06372 backend/docs/v5/RESEARCH_BROWSER_AND_SOURCE_POLICY.md §2
 */
final readonly class RobotsRules
{
    /** ما بعد هذا الحجم لا يُقرأ منه، كما يفعل غيرُنا من القرّاء */
    public const MAX_BYTES = 500 * 1024;

    /** @param list<array{0: bool, 1: string}> $rules أمسموحٌ، والنمط @param ?int $delay ثوانٍ يطلبها الموقعُ بين طلبين (`Crawl-delay`) */
    private function __construct(public array $rules, public ?string $unread = null, public ?int $delay = null)
    {
    }

    /** لا ملفَّ، فلا منع */
    public static function none(): self
    {
        return new self([]);
    }

    public static function unread(string $why): self
    {
        return new self([], $why);
    }

    /** @param array{rules?: list<array{0: bool, 1: string}>, unread?: ?string, delay?: ?int} $kept كما خرج من `kept()` */
    public static function from(array $kept): self
    {
        return new self($kept['rules'] ?? [], $kept['unread'] ?? null, $kept['delay'] ?? null);
    }

    /** @return array{rules: list<array{0: bool, 1: string}>, unread: ?string, delay: ?int} */
    public function kept(): array
    {
        return ['rules' => $this->rules, 'unread' => $this->unread, 'delay' => $this->delay];
    }

    public static function of(string $text, string $agent): self
    {
        $us = strtolower(explode('/', $agent)[0]);
        $of = ['us' => [], '*' => []];
        $named = false;
        $now = $delay = [];
        $body = false;
        // علامةُ الترميز أوّلَ الملف ليست من السطر الأول، وبها كان المنعُ كلُّه يسقط
        $text = (string) preg_replace('/^(?:\xEF\xBB\xBF)+/', '', self::utf8(substr($text, 0, self::MAX_BYTES)));
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (! preg_match('/^\s*([a-z-]+)\s*:\s*(.*?)\s*$/i', (string) preg_replace('/#.*/', '', $line), $m)) continue;
            $key = strtolower($m[1]);
            if ($key === 'user-agent') {
                if ($body) [$now, $body] = [[], false];
                $name = strtolower($m[2]);
                if ($name === '*') $now[] = '*';
                elseif ($name !== '' && str_starts_with($us, $name)) {
                    $now[] = 'us';
                    $named = true;
                }
            } elseif ($key === 'allow' || $key === 'disallow') {
                $body = true;
                if ($m[2] !== '') foreach ($now as $g) $of[$g][] = [$key === 'allow', $m[2]];
            } elseif ($key === 'crawl-delay') {
                $body = true;
                if (is_numeric($m[2]) && $m[2] > 0) foreach ($now as $g) $delay[$g] = max($delay[$g] ?? 0, (int) ceil(min(86400, (float) $m[2])));
            }
        }

        return new self($named ? $of['us'] : $of['*'], null, $delay[$named ? 'us' : '*'] ?? null);
    }

    /** ملفٌّ حُفظ بـUTF-16 يُقرأ أيضاً: قواعدُه لا تسقط لترميزه */
    private static function utf8(string $t): string
    {
        return match (substr($t, 0, 2)) {
            "\xFF\xFE" => mb_convert_encoding(substr($t, 2), 'UTF-8', 'UTF-16LE'),
            "\xFE\xFF" => mb_convert_encoding(substr($t, 2), 'UTF-8', 'UTF-16BE'),
            default => $t,
        };
    }

    public function allows(string $url): bool
    {
        $query = parse_url($url, PHP_URL_QUERY);
        $path = rawurldecode((parse_url($url, PHP_URL_PATH) ?: '/') . (is_string($query) && $query !== '' ? '?' . $query : ''));
        $best = [-1, true];
        foreach ($this->rules as [$allow, $pattern]) {
            $long = strlen($pattern);
            if (($long > $best[0] || ($long === $best[0] && $allow)) && self::hits(rawurldecode($pattern), $path)) $best = [$long, $allow];
        }

        return $best[1];
    }

    /** `*` أيُّ شيء، و`$` نهايةُ العنوان. بحثٌ متتابعٌ لا تعبيرٌ نمطيّ: لا يُبطئه نمطٌ كتبه غريب */
    private static function hits(string $pattern, string $path): bool
    {
        $end = str_ends_with($pattern, '$');
        $parts = explode('*', $end ? substr($pattern, 0, -1) : $pattern);
        $first = array_shift($parts);
        if (! str_starts_with($path, $first)) return false;
        $at = strlen($first);
        if ($parts === []) return ! $end || $at === strlen($path);
        $last = $end ? (string) array_pop($parts) : '';
        foreach ($parts as $p) {
            if ($p === '') continue;
            $found = strpos($path, $p, $at);
            if ($found === false) return false;
            $at = $found + strlen($p);
        }

        return ! $end || $last === '' || (strlen($path) - strlen($last) >= $at && str_ends_with($path, $last));
    }
}
