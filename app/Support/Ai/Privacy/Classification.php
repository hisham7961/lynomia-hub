<?php

namespace App\Support\Ai\Privacy;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Privacy/Classification.php
 *
 * درجاتُ الحساسية الأربع وترتيبُها. درجةٌ لا نعرفها أعلى من كلِّ سقف، وسقفٌ لا نعرفه لا يحمل شيئاً.
 */
final class Classification
{
    public const PUBLIC = 'public';

    public const INTERNAL = 'internal';

    public const CONFIDENTIAL = 'confidential';

    public const RESTRICTED = 'restricted';

    /** من الأدنى إلى الأعلى */
    public const LABELS = [self::PUBLIC => 'عام', self::INTERNAL => 'داخلي', self::CONFIDENTIAL => 'سري', self::RESTRICTED => 'مقيد'];

    public const MEANS = [
        self::PUBLIC => 'ما هو منشور خارج الشركة أصلاً.',
        self::INTERNAL => 'أحوال الشركة وأرقامها وأسماء ما تملكه، دون تسمية شخص أو عميل أو مورد.',
        self::CONFIDENTIAL => 'العملاء والموردون والموظفون بأسمائهم، وما كتبه الناس، ومبالغ السجلات والعقود.',
        self::RESTRICTED => 'ما يخص فرداً: هاتفه وهويته وراتبه وحضوره وإجازته. ومعه أرقام الحسابات وكل سر.',
    ];

    /** @return list<string> */
    public static function levels(): array
    {
        return array_keys(self::LABELS);
    }

    public static function known(?string $level): bool
    {
        return $level !== null && isset(self::LABELS[$level]);
    }

    public static function exceeds(string $level, string $ceiling): bool
    {
        return ! self::known($ceiling) || self::rank($level) > self::rank($ceiling);
    }

    /** أعلاها. وبلا درجةٍ واحدة «عام»: لم يُحمل شيء */
    public static function highest(string ...$levels): string
    {
        $top = self::PUBLIC;
        foreach ($levels as $l) if (self::rank($l) > self::rank($top)) $top = $l;

        return self::known($top) ? $top : self::RESTRICTED;
    }

    public static function label(?string $level): string
    {
        return self::LABELS[$level ?? ''] ?? 'غير معروفة';
    }

    private static function rank(string $level): int
    {
        $at = array_search($level, self::levels(), true);

        return $at === false ? PHP_INT_MAX : $at;
    }
}
