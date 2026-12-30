<?php

namespace App\Support\Connect\Hooks;

/**
 * كم يُترك ما فشل قبل أن يُعاد: أطولَ في كلِّ مرّة، ولا بقدر ما يُترك آخرُ فشل معه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Events/Pause.php
 */
final class Pause
{
    /** بعد كذا مرّةً تُوضع جانباً وتنتظر شخصاً: نحو خمس ساعات */
    public const TRIES = 7;

    private const SECONDS = 20;

    private const LONGEST_SECONDS = 10_800;

    /** @param  int  $tries  كم مرّةً فشل، وهذه منها */
    public static function after(int $tries, int $least = 0): int
    {
        $wait = max($least, min(self::LONGEST_SECONDS, self::SECONDS * 4 ** max(0, min(12, $tries - 1))));

        return $wait + random_int(0, max(1, intdiv($wait, 4)));
    }
}
