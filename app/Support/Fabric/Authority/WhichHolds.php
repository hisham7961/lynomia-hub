<?php

namespace App\Support\Fabric\Authority;

use Carbon\CarbonImmutable;

/**
 * أيُّ قرارٍ يسري في أيِّ يوم: اللاحقُ يأخذ أيّامَه ممّا قبله، وما لم يذكره يبقى كما كان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Authority/WhichHolds.php
 */
final class WhichHolds
{
    /**
     * @template T
     *
     * @param  list<array{from: ?string, to: ?string, what: T}>  $decided  بترتيب القرار
     * @return list<array{from: ?string, to: ?string, what: T|null}>  بلا ثغرةٍ وبترتيب الأيّام؛ null حيث لم يقرّر أحد
     */
    public static function divided(array $decided): array
    {
        $parts = [['from' => null, 'to' => null, 'what' => null]];
        foreach ($decided as $one) {
            $next = [];
            foreach ($parts as $part) {
                $isApart = ($one['to'] !== null && $part['from'] !== null && $one['to'] < $part['from']) || ($one['from'] !== null && $part['to'] !== null && $one['from'] > $part['to']);
                if ($isApart) {
                    $next[] = $part;
                    continue;
                }
                if ($one['from'] !== null && ($part['from'] === null || $part['from'] < $one['from'])) $next[] = ['to' => self::beside($one['from'], -1)] + $part;
                $next[] = ['from' => self::later($part['from'], $one['from']), 'to' => self::earlier($part['to'], $one['to']), 'what' => $one['what']];
                if ($one['to'] !== null && ($part['to'] === null || $part['to'] > $one['to'])) $next[] = ['from' => self::beside($one['to'], 1)] + $part;
            }
            $parts = $next;
        }

        return self::joined($parts);
    }

    /** آخرُ أوّلَي يومين، والفارغُ منذ البداية */
    public static function later(?string $one, ?string $other): ?string
    {
        return $one === null || $other === null ? $one ?? $other : max($one, $other);
    }

    /** وأوّلُ آخرَي يومين، والفارغُ بلا نهاية */
    public static function earlier(?string $one, ?string $other): ?string
    {
        return $one === null || $other === null ? $one ?? $other : min($one, $other);
    }

    public static function beside(string $day, int $days): string
    {
        return CarbonImmutable::parse($day)->addDays($days)->toDateString();
    }

    /**
     * اثنان متلاصقان يقولان الشيءَ نفسَه واحد.
     *
     * @template T
     *
     * @param  list<array{from: ?string, to: ?string, what: T}>  $parts
     * @return list<array{from: ?string, to: ?string, what: T}>
     */
    private static function joined(array $parts): array
    {
        $found = [];
        foreach ($parts as $part) {
            $last = array_key_last($found);
            if ($last !== null && $found[$last]['what'] === $part['what']) $found[$last]['to'] = $part['to'];
            else $found[] = $part;
        }

        return $found;
    }
}
