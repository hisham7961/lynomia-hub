<?php

namespace App\Support\Connect\Manifest;

use App\Support\Connect\Contracts\Refused;
use Illuminate\Support\Arr;

/**
 * المواضعُ التي تُملأ في مضيفٍ أو مسارٍ أو استعلامٍ أو متنٍ حين يُسأل شيء: `{shop}`، `{since}`. القيمةُ تدخل مرّةً ولا
 * تُقرأ ثانيةً، فلا يفتح ما أُدخل موضعاً آخر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Manifest/Blanks.php
 */
final class Blanks
{
    private const BLANK = '/\{((?:secret:|own:)?[a-z][a-z0-9_]{0,39})\}/';

    /** ما يضعه القارئُ من عنده. وكلُّ ما عداه إعدادٌ للحساب. */
    public const WORDS = ['since', 'until', 'day', 'source', 'currency', 'size', 'page', 'offset', 'cursor', 'key', ...self::PARTS, 'report'];

    /** يومٌ بثلاثة أرقام، لمن يريده كذلك. */
    public const PARTS = ['since_year', 'since_month', 'since_day', 'until_year', 'until_month', 'until_day'];

    /** اسمُ الشيء في قائمةٍ يُكتب مرّةً لكلِّ رقمٍ يُسأل عنه. */
    public const EACH = '*';

    /** ما يجوز وسطَ نصٍّ هو نفسُه سؤال: لا شيءَ يستطيع أن ينهيه. */
    private const HARMLESS = '/^[\p{L}\p{N}_.:+-]{1,200}$/uD';

    private const LABEL = '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D';

    /** @return list<string> */
    public static function in(mixed $template): array
    {
        if (is_array($template)) {
            return array_values(array_unique(array_merge(...array_map(self::in(...), array_values($template)), ...array_map(self::in(...), array_map(strval(...), array_keys($template))))));
        }

        return is_string($template) && preg_match_all(self::BLANK, $template, $met) > 0 ? array_values(array_unique($met[1])) : [];
    }

    public static function isForEach(mixed $template): bool
    {
        return is_array($template) && array_keys($template) === [self::EACH];
    }

    public static function isAlone(string $template): bool
    {
        return preg_match('/^\{[a-z:_0-9]+\}$/D', $template) === 1 && count(self::in($template)) === 1;
    }

    /**
     * جزءٌ واحدٌ من اسم. وإعدادٌ فيه نقطةٌ أو شرطةٌ مائلةٌ أو نقطتان ليس جزءاً من اسم.
     *
     * @param  array<string, string>  $settings
     */
    public static function host(string $template, array $settings): string
    {
        return strtolower((string) preg_replace_callback(self::BLANK, static function (array $met) use ($settings): string {
            $value = strtolower((string) ($settings[$met[1]] ?? ''));

            return preg_match(self::LABEL, $value) === 1 ? $value : throw new Refused(Refused::NOT_ASKED, 'setting_unfit');
        }, $template));
    }

    /** @param  array<string, scalar|null>  $words */
    public static function path(string $template, array $words): string
    {
        return (string) preg_replace_callback(self::BLANK, static function (array $met) use ($words): string {
            $value = (string) ($words[$met[1]] ?? '');

            // النقطتان بعد التهريب تبقيان نقطتين، وتقودان مجلّداً إلى أعلى.
            return trim($value, '.') === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1
                ? throw new Refused(Refused::NOT_ASKED, 'word_unfit')
                : rawurlencode($value);
        }, $template);
    }

    /**
     * استعلامٌ أو متن. الموضعُ الذي يقف وحده يأخذ قيمتَه كما هي، ويُترك باسمه حيث لا قيمة. والذي وسطَ نصٍّ لا يأخذ إلا ما لا
     * ينهي ذلك النصّ.
     *
     * @param  array<string, scalar|null>  $words
     */
    public static function fill(mixed $template, array $words): mixed
    {
        if (self::isForEach($template)) {
            return array_map(static fn (string $key): mixed => self::fill($template[self::EACH], ['key' => $key] + $words), array_values((array) ($words['keys'] ?? [])));
        }

        if (is_array($template)) {
            $filled = [];

            foreach ($template as $name => $one) {
                $value = self::fill($one, $words);

                if ($value !== null || $one === null) {
                    $filled[$name] = $value;
                }
            }

            return array_is_list($template) ? array_values($filled) : $filled;
        }

        if (! is_string($template) || self::in($template) === []) {
            return $template;
        }

        if (self::isAlone($template)) {
            return $words[self::in($template)[0]] ?? null;
        }

        foreach (self::in($template) as $name) {
            if (($words[$name] ?? null) === null) {
                return null;
            }
        }

        return preg_replace_callback(self::BLANK, static fn (array $met): string => preg_match(self::HARMLESS, (string) $words[$met[1]]) === 1
            ? (string) $words[$met[1]]
            : throw new Refused(Refused::NOT_ASKED, 'word_unfit'), $template);
    }

    /**
     * هل ما سيُسأل هو هذا القالبُ بمواضعه مملوءةً ولا شيءَ زيادة.
     *
     * @param  array<string, string>  $settings  قيمٌ معروفة: موضعُها يُلزَم بها
     */
    public static function fits(mixed $template, mixed $given, array $settings = [], bool $isPath = false): bool
    {
        if (self::isForEach($template)) {
            return is_array($given) && $given !== [] && array_is_list($given) && Arr::every($given, static fn (mixed $one): bool => self::fits($template[self::EACH], $one, $settings));
        }

        if (is_array($template)) {
            if (! is_array($given) || array_diff(array_map(strval(...), array_keys($given)), array_map(strval(...), array_keys($template))) !== []) {
                return false;
            }

            foreach ($template as $name => $one) {
                $isThere = array_key_exists($name, $given);

                if ($isThere ? ! self::fits($one, $given[$name], $settings) : ! self::mayBeMissing($one)) {
                    return false;
                }
            }

            return true;
        }

        if (! is_string($template) || self::in($template) === []) {
            return $template === $given || (is_scalar($template) && is_scalar($given) && (string) $template === (string) $given);
        }

        if (! is_scalar($given)) {
            return false;
        }

        $ways = preg_split(self::BLANK, $template, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $way = '';

        foreach ($ways as $nth => $part) {
            $way .= match (true) {
                $nth % 2 === 0 => preg_quote($part, '~'),
                array_key_exists($part, $settings) => preg_quote($isPath ? rawurlencode($settings[$part]) : $settings[$part], '~'),
                $isPath => '(?!\.{1,2}(?:/|$))[^/?#\s\\\\]+',
                self::isAlone($template) => '[\s\S]*',
                default => '[\p{L}\p{N}_.:+-]+',
            };
        }

        return preg_match('~^'.$way.'$~uD', (string) $given) === 1;
    }

    private static function mayBeMissing(mixed $template): bool
    {
        return is_string($template) && self::in($template) !== [];
    }
}
