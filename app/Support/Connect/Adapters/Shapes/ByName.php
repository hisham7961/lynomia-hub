<?php

namespace App\Support\Connect\Adapters\Shapes;

/**
 * إلى أيِّ نوعِ كلفةٍ تنتمي خدمةُ سحابة، بكلماتٍ في اسمها. السحاباتُ تسمّي مئاتِ الخدمات ولا تسمّي أنواعاً. وما لا
 * توافقه كلمةٌ «غير ذلك» لا أقربُها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/ByName.php
 */
final class ByName
{
    /** @var array<string, list<string>>|null النوعُ ⇒ كلماتُه، من `resources/data/connect_kinds_of_cost.php` */
    private static ?array $kinds = null;

    public static function of(string $name): string
    {
        $name = mb_strtolower($name);

        self::$kinds ??= require resource_path('data/connect_kinds_of_cost.php');

        foreach (self::$kinds as $kind => $words) {
            foreach ($words as $word) {
                if (preg_match('/(?<![a-z0-9])'.preg_quote($word, '/').'/', $name) === 1) {
                    return $kind;
                }
            }
        }

        return 'other';
    }
}
