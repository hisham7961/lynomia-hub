<?php

namespace App\Support\Connect\Files\Shapes;

use RuntimeException;

/**
 * لماذا لا يؤخذ سطر، وأيُّ حقلٍ فيه السبب. ولا يُعاد ما يقف فيه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Files/Shapes/Unreadable.php
 */
final class Unreadable extends RuntimeException
{
    public function __construct(public readonly string $why, public readonly ?string $field = null)
    {
        parent::__construct($why);
    }
}
