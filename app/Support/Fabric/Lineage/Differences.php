<?php

namespace App\Support\Fabric\Lineage;

use App\Support\Fabric\Datasets\Dataset;
use App\Support\Fabric\Datasets\Field;
use App\Support\Fabric\Datasets\Words;
use App\Support\Fabric\Identity\Sides;
use App\Support\Fabric\Intake\Reads;
use App\Support\Money\CurrencyCode;
use App\Support\Platform\BusinessDate;
use Carbon\CarbonImmutable;

/**
 * ما تغيّر بين حالتين، حقلاً حقلاً بكلامنا. من هو العميلُ وما قاله البنكُ لا يُعرضان: يُقال إنهما تغيّرا لا غير.
 */
final class Differences
{
    /**
     * @param  ?array<string, mixed>  $was  null = أوّلُ ما قيل، فكلُّ ما فيه جديد
     * @param  array<string, mixed>  $is
     * @return list<array{field: string, label: string, was: ?string, is: ?string, isHidden: bool}>
     */
    public static function between(Dataset $set, ?array $was, array $is): array
    {
        $found = [];
        foreach ($set->fields as $name => $field) {
            [$old, $new] = [$was[$name] ?? null, $is[$name] ?? null];
            if ($old === $new) continue;
            $isHidden = in_array($name, $set->withheld(), true);
            $found[] = ['field' => $name, 'label' => Words::field($name), 'was' => $isHidden ? null : self::say($set, $field, $old, $was ?? []), 'is' => $isHidden ? null : self::say($set, $field, $new, $is), 'isHidden' => $isHidden];
        }
        foreach ($set->children as $name => $part) {
            [$old, $new] = [$was[$name] ?? [], $is[$name] ?? []];
            if ($old !== $new) $found[] = ['field' => $name, 'label' => Words::dataset($name), 'was' => $was === null ? null : (string) count($old), 'is' => (string) count($new), 'isHidden' => false];
        }

        return $found;
    }

    /** @param array<string, mixed> $row الصفُّ الذي فيه القيمة، فمنه عملتُها */
    public static function say(Dataset $set, Field $field, mixed $value, array $row): ?string
    {
        if ($value === null) return null;
        $currency = ($in = Reads::currencyOf($field)) === null ? null : $row[$in] ?? null;

        return match ($field->type) {
            'money' => Sides::money((string) $value, $currency === null ? null : (string) $currency),
            'moment' => CarbonImmutable::parse((string) $value, 'UTC')->setTimezone(BusinessDate::tz())->format('Y-m-d H:i'),
            'one_of' => Words::word($set->key, $field->key, (string) $value),
            'currency' => CurrencyCode::label((string) $value),
            'flag' => $value ? 'نعم' : 'لا',
            'list' => implode('، ', array_map('strval', (array) $value)),
            'map' => implode('، ', array_map(static fn (string|int $name, mixed $one): string => Words::elsewhere((string) $name) . ": {$one}", array_keys((array) $value), (array) $value)),
            default => (string) $value,
        };
    }
}
