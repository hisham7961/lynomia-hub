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
}
