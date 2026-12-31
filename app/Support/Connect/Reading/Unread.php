<?php

namespace App\Support\Connect\Reading;

use RuntimeException;

/**
 * قيمةٌ ليست ما يقوله البيان. والكلمةُ من كلمات الردّ عند الإدخال؛ والقيمةُ نفسُها ليست فيها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Reading/Unread.php
 */
final class Unread extends RuntimeException
{
    public function __construct(public readonly string $why, public readonly ?string $field = null)
    {
        parent::__construct($why);
    }
}
