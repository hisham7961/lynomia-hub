<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;

/**
 * صفحةٌ قاد إليها البحث، بلا ما بعد علامة السؤال. وعنوانان لا يختلفان إلا هناك يبقيان صفّين تميّزهما بصمة، فلا تضيع
 * نقرةٌ لأيٍّ منهما.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/SearchConsole.php
 */
final class SearchConsole implements ShapesARow
{
    /** أين تقف الصفحةُ بين ما يسأل عنه البيان. */
    private const PAGE = 1;

    public function shape(string $dataset, array $told): array
    {
        $address = $told['keys'][self::PAGE] ?? null;

        if (! is_string($address)) {
            return [$told];
        }

        $page = substr($address, 0, strcspn($address, '?#'));

        return [$told + ['@page' => $page, '@address' => $page === $address ? $page : $page.'|'.substr(hash('sha256', $address), 0, 32)]];
    }
}
