<?php

namespace App\Support\Connect\Build;

use App\Support\Fabric\Datasets\Datasets;
use App\Support\Fabric\Datasets\Words as Named;

/** جملُ كتابة الموصلات، من `resources/data/connect_build_words.php`. للشاشة والجوال، فلا يُقال الشيءُ بجملتين. */
final class Words
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $all = null;

    public static function of(string $group, ?string $code): string
    {
        $said = $code === null ? '' : self::all()[$group][$code] ?? $code;

        return is_string($said) ? $said : (string) $code;
    }

    public static function has(string $group, string $code): bool
    {
        return isset(self::all()[$group][$code]);
    }

    /** @return array{name: string, says: string} */
    public static function step(string $step): array
    {
        $its = (array) (self::all()['steps'][$step] ?? []);

        return ['name' => (string) ($its['name'] ?? $step), 'says' => (string) ($its['says'] ?? '')];
    }

    /** ما منع: «خطأ:الموضع:لماذا» يصير موضعَه وجملتَه، وما سواه جملتَه. وما جاء من طلبٍ لا يُعاد كما كُتب */
    public static function problem(string $code): string
    {
        [$what, $at, $why] = explode(':', $code, 3) + [1 => null, 2 => null];
        if ($what === 'fault') return self::place((string) $at).': '.self::fault((string) $why);
        $said = self::has('problems', $what) ? self::of('problems', $what) : self::of('problems', 'other');

        return $at === null || $at === 'other' || $at === 'text' ? $said : $said.' ('.self::place($at).')';
    }

    public static function fault(string $why): string
    {
        return self::has('faults', $why) ? self::of('faults', $why) : self::of('faults', 'other');
    }

    /** موضعٌ في البيان كما يقرؤه شخص: `datasets.orders.ask.path` تصير «الطلبات: السؤال، العنوان» */
    public static function place(string $at): string
    {
        $parts = array_values(array_filter(explode('.', $at), static fn (string $one): bool => $one !== ''));
        $first = '';
        if (($parts[0] ?? '') === 'datasets') {
            $first = isset($parts[1]) ? self::dataset($parts[1]) : 'البيانات';
            $parts = array_slice($parts, 2);
        }
        $said = [];
        $isOfAMap = false;
        foreach ($parts as $one) {
            $said[] = $isOfAMap ? Named::field($one) : (ctype_digit($one) ? '#'.((int) $one + 1) : self::of('words', $one));
            $isOfAMap = $one === 'map';
        }

        return match (true) {
            $first === '' => implode('، ', $said) ?: 'الموصل',
            $said === [] => $first,
            default => $first.': '.implode('، ', $said),
        };
    }

    public static function dataset(string $key): string
    {
        return isset(Datasets::all()[$key]) ? Named::dataset($key) : $key;
    }

    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        return self::$all ??= require resource_path('data/connect_build_words.php');
    }
}
