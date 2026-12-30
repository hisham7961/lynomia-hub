<?php

namespace App\Support\Connect\Adapters\Shapes;

use App\Support\Connect\Contracts\ShapesARow;
use Brick\Math\Exception\MathException;

/**
 * سحابةُ جوجل تقول الخوادمَ والأقراصَ بالمنطقة، كلُّ منطقةٍ باسمها، والكلفةَ جدولاً بلا أسماء تقف خصومُه بجانب المبلغ
 * الذي تُنقصه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Adapters/Shapes/GoogleCloud.php
 */
final class GoogleCloud implements ShapesARow
{
    private const COLUMNS = ['day', 'month', 'service', 'project', 'type', 'currency', 'cost', 'credits'];

    public function shape(string $dataset, array $told): array
    {
        return $dataset === 'cost_lines' ? $this->costs($told) : $this->things($told);
    }

    /**
     * @param  array<string, mixed>  $told
     * @return list<array<string, mixed>>
     */
    private function costs(array $told): array
    {
        $values = array_column((array) ($told['f'] ?? []), 'v');

        if (count($values) !== count(self::COLUMNS)) {
            return [$told];
        }

        $line = array_combine(self::COLUMNS, $values);
        $line['of_project'] = $line['project'] ?? 'none';
        $rows = [['kind' => $line['type'], 'amount' => $line['cost'], 'category' => $line['type'] === 'tax' ? 'tax' : ByName::of((string) $line['service'])] + $line];

        if (! self::isNothing($line['credits'])) {
            $rows[] = ['kind' => 'credit', 'amount' => $line['credits'], 'category' => 'credit'] + $line;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $told
     * @return list<array<string, mixed>>
     */
    private function things(array $told): array
    {
        $all = [];

        foreach ((array) ($told['items'] ?? []) as $zone) {
            foreach ([...(array) ($zone['instances'] ?? []), ...(array) ($zone['disks'] ?? [])] as $one) {
                $all[] = ['@zone' => is_string($one['zone'] ?? null) ? basename($one['zone']) : null, '@used' => empty($one['users']) ? 'free' : 'used'] + (array) $one;
            }
        }

        return $all;
    }

    private static function isNothing(mixed $amount): bool
    {
        try {
            return $amount === null || Amounts::number($amount)->isZero();
        } catch (MathException) {
            return false;
        }
    }
}
