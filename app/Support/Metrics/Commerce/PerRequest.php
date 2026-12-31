<?php

namespace App\Support\Metrics\Commerce;

/** الشاشةُ ومتابعتُها تسألان الكتابَ نفسَه: يُبنى مرّةً في الطلب الواحد. وخارجَ طلبٍ على مسار (عملٌ مجدولٌ مثلاً) لا يُحفظ شيء */
final class PerRequest
{
    /**
     * @template T
     *
     * @param  callable(): T  $make
     * @return T
     */
    public static function once(string $key, callable $make): mixed
    {
        $r = request();
        if ($r->route() === null) return $make();
        if (! $r->attributes->has($key = 'commerce.' . $key)) $r->attributes->set($key, $make());

        return $r->attributes->get($key);
    }

    /**
     * وجوابٌ يتبع جداولَه وحدَها: يُحفظ للطلب، وللأمر المجدول أيضاً، ويُعاد سؤالُه متى كُتب في واحدٍ منها.
     *
     * @template T
     *
     * @param  list<string>  $tables
     * @param  callable(): T  $make
     * @return T
     */
    public static function stamped(string $key, array $tables, callable $make): mixed
    {
        $kept = request()->attributes;
        if (! $kept->has($key = 'commerce.' . $key . hub_data_stamp($tables))) $kept->set($key, $make());

        return $kept->get($key);
    }
}
