<?php

namespace App\Support\Connect\Files;

use App\Support\Connect\Files\Kinds\Kinds;
use App\Support\Connect\Files\Kinds\Labels;
use App\Support\Fabric\Datasets\Words;

/**
 * ما وُجد في ملفٍّ ولماذا لم يُفعل شيء، جملاً عربيّة. والرمزُ يبقى لمن يعمل به.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Sentences.php
 */
final class Sentences
{
    /** @var array<string, array<string, string>>|null */
    private static ?array $all = null;

    /** @param  array{code: string, level: string, with: array<string, mixed>}  $finding */
    public static function finding(array $finding): string
    {
        $with = [];
        foreach ($finding['with'] as $name => $one) {
            $said = is_array($one) ? array_map(static fn (mixed $each): string => $name === 'fields' ? Labels::field((string) $each) : (string) $each, $one) : [(string) $one];
            $with[$name] = $said === [] || $said === [''] ? 'لا شيء' : implode('، ', $said);
        }

        return self::filled(self::of('findings', $finding['code']), $with);
    }

    /** لماذا رُدّ سطر: بكلمات القارئ، أو كلماتِ باب الحقائق */
    public static function line(string $why): string
    {
        return self::has('lines', $why) ? self::of('lines', $why) : Words::refused($why);
    }

    /** لماذا رُفض ملفٌّ أو توقّف أو تُرك */
    public static function why(?string $why): ?string
    {
        return $why === null ? null : self::of('refused', $why);
    }

    /** ما وقف في طريق شكلٍ أو أيِّ شيءٍ طُلب: كلمة، أو `shape.` وما فيه */
    public static function problem(string $problem): string
    {
        if (! str_starts_with($problem, 'shape.')) return self::of(self::has('problems', $problem) ? 'problems' : 'refused', $problem);

        [$code, $what] = [...explode(':', substr($problem, 6), 2), ''];

        return self::filled(self::of('shape', $code), ['what' => in_array($code, ['column_unknown', 'never_taken'], true) ? $what : Labels::field($what)]);
    }

    public static function kind(string $key): string
    {
        return Kinds::find($key)?->isPrepared === true ? self::of('kinds', $key) : Words::dataset($key);
    }

    /** كلمةٌ من مجموعة. وما لا جملةَ له يعود رمزُه */
    public static function of(string $group, string $code): string
    {
        return self::group($group)[$code] ?? $code;
    }

    public static function has(string $group, string $code): bool
    {
        return isset(self::group($group)[$code]);
    }

    /** @return array<string, string> */
    public static function group(string $group): array
    {
        self::$all ??= require resource_path('data/file_words.php');

        return self::$all[$group] ?? [];
    }

    /** @param  array<string, string>  $with */
    private static function filled(string $said, array $with): string
    {
        return strtr($said, array_combine(array_map(static fn (string $name): string => ':' . $name, array_keys($with)), $with));
    }
}
