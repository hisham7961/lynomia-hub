<?php

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;

/**
 * يومٌ بلا ساعة: `Y-m-d` في العمود على المحرّكين. صيغةُ `date` في Eloquent تكتب معه منتصفَ الليل، وSQLite تحفظ ما كُتب، فلا يطابقه `where`.
 *
 * @implements CastsAttributes<CarbonImmutable, mixed>
 */
final class Day implements CastsAttributes
{
    public function get($model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse(substr((string) $value, 0, 10), 'UTC');
    }

    public function set($model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : ($value === null ? null : substr((string) $value, 0, 10));
    }
}
