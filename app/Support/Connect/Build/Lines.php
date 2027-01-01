<?php

namespace App\Support\Connect\Build;

use Illuminate\Support\Arr;

/**
 * ما اقتُرح لبيان، سطراً سطراً: أين يقف، وعلى ماذا يستند، وكم هو مؤكَّد، وما قال فيه شخص. وما يتوقّف عليه شيء (إلى أين يذهب حقّ، ولمن
 * الصفّ، والمبلغُ والعملةُ واليومُ والحال) ينتظر شخصاً أيّاً كان من اقترحه. والباقي وحدَه يقف في البيان من فوره.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Build/Lines.php
 */
final class Lines
{
    public const WAITING = 'waiting';

    public const STOOD = 'stood';

    public const TAKEN = 'taken';

    public const LEFT = 'left';

    public const SURE = 'sure';

    public const LIKELY = 'likely';

    public const GUESSED = 'guess';

    public const MOST = 600;

    private const MOST_SAID = 6_000;

    private const WAITS_BY_TYPE = ['money', 'currency', 'moment', 'day', 'one_of', 'person', 'private', 'key', 'rate', 'quantity'];

    private const WAITS_BY_NAME = ['sku', 'barcode', 'number', 'order_number', 'order_key', 'lot'];

    private const WAITS_BY_PLACE = '/^(?:hosts|settings|auth|probe|sources|costs|messages)(?:\.|$)/';

    /**
     * @param  mixed  $value  as it would stand in the manifest
     * @param  ?string  $says  the very words it rests on
     * @param  ?string  $source  where they stand: an address, or a place in a description
     * @return array<string, mixed>
     */
    public static function line(string $at, mixed $value, string $because, string $sure, string $by, ?string $says = null, ?string $source = null, ?string $type = null): array
    {
        $needs = self::needsAPerson($at, $type) || self::isAPost($at, $value);

        return [
            'at' => $at, 'value' => $value, 'because' => $because, 'sure' => $sure, 'by' => $by, 'says' => $says === null ? null : mb_substr($says, 0, self::MOST_SAID), 'source' => $source === null ? null : mb_substr($source, 0, 400),
            'type' => $type, 'needs' => $needs, 'state' => $needs ? self::WAITING : self::STOOD,
        ];
    }

    public static function needsAPerson(string $at, ?string $type): bool
    {
        $field = (string) Arr::last(explode('.', $at));

        return preg_match(self::WAITS_BY_PLACE, $at) === 1 || (str_contains($at, '.map.') && ($type === null || in_array($type, self::WAITS_BY_TYPE, true) || in_array($field, [...self::WAITS_BY_NAME, 'key', 'seen_at', 'is_gone'], true)));
    }

    private static function isAPost(string $at, mixed $value): bool
    {
        return preg_match('/(?:^|\.)ask$/', $at) === 1 && is_array($value) && strtoupper((string) (is_scalar($value['method'] ?? null) ? $value['method'] : 'GET')) !== 'GET';
    }

    /**
     * @param  list<array<string, mixed>>  $standing
     * @param  list<array<string, mixed>>  $new
     * @return list<array<string, mixed>>
     */
    public static function with(array $standing, array $new): array
    {
        $last = max([0, ...array_column($standing, 'id')]);

        foreach ($new as $one) {
            if (count($standing) >= self::MOST) {
                break;
            }

            if (Arr::some($standing, static fn (array $its): bool => $its['at'] === $one['at'] && $its['value'] == $one['value'] && ($its['source'] ?? null) === ($one['source'] ?? null))) {
                continue;
            }

            $standing[] = ['id' => ++$last] + $one;
        }

        return $standing;
    }

    /** @param  array<string, mixed>  $told  @param  array<string, mixed>  $line  @return array<string, mixed> */
    public static function put(array $told, array $line): array
    {
        Arr::set($told, $line['at'], $line['value']);

        return $told;
    }

    /** @param list<array<string, mixed>> $lines @param array<string, mixed> $told @return list<array<string, mixed>> */
    public static function after(array $lines, array $told): array
    {
        return array_map(static fn (array $one): array => $one['state'] === self::STOOD && Arr::get($told, $one['at']) != $one['value'] ? ['state' => self::LEFT] + $one : $one, $lines);
    }

    /** @param  list<array<string, mixed>>  $lines  @return list<array<string, mixed>> */
    public static function waiting(array $lines): array
    {
        return array_values(array_filter($lines, static fn (array $one): bool => $one['state'] === self::WAITING));
    }
}
