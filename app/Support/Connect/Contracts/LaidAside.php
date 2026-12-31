<?php

namespace App\Support\Connect\Contracts;

use RuntimeException;

/**
 * يقوله شكل: هذا الصفُّ وحده لا يؤخذ، ولماذا. ما بجانبه يمضي، وما نُحّي يُقال.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/LaidAside.php
 */
final class LaidAside extends RuntimeException
{
    /** @param  ?string  $key  رقمُه، حيث يقول المزوّدُ عن أيِّ شيءٍ يتكلّم */
    public function __construct(public readonly string $why, public readonly ?string $key = null)
    {
        parent::__construct($why);
    }
}
