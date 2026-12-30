<?php

namespace App\Support\Fabric\Datasets;

use InvalidArgumentException;

/** نوعٌ لا تعريفَ له */
final class UnknownDataset extends InvalidArgumentException
{
    public function __construct(string $key)
    {
        parent::__construct("نوعُ حقائقَ غيرُ معروف: {$key}");
    }
}
