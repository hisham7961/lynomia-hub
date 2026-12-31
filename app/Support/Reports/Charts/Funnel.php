<?php

namespace App\Support\Reports\Charts;

/**
 * **كم بلغ كلَّ خطوة، وكم توقّف قبلها.** كلُّ خطوةٍ ممّن بلغ التي قبلها، فلا تزيد عنها؛ وما خالف ذلك ليس قُمعاً ولا يُرسم.
 * والنسبةُ ممّا قبلها، والعرضُ من أوّلها. وخطوةٌ لا يُعرف عددُها بلا عرضٍ ولا نسبة، ولا نسبةَ لما بعدها.
 *
 * الأصل: premier-dash bcbd06372 backend/resources/js/components/charts/Funnel.vue
 */
final class Funnel
{
    /**
     * @param  list<array{key: string, name: string, value: ?int}>  $steps
     * @return list<array<string, mixed>>|null  يُزاد فيها `width` من الأولى و`onward` ممّا قبلها، مئويّتان
     */
    public static function of(array $steps): ?array
    {
        $first = $steps[0]['value'] ?? null;
        if (! $first) return null;
        $out = [];
        $least = $first;
        $before = null;
        foreach ($steps as $i => $s) {
            $v = $s['value'];
            if ($v !== null && $v > $least) return null;
            $out[] = ['width' => $v === null ? null : self::width($v, $first), 'onward' => $i === 0 || $v === null || ! $before ? null : self::share($v, $before)] + $s;
            $least = $v ?? $least;
            $before = $v;
        }

        return $out;
    }

    /** ما بلغها أحدٌ فلها عمود، وما توقّف قبلها أحدٌ فليست كاملة */
    private static function width(int $v, int $of): float
    {
        return $v === 0 || $v === $of ? $v * 100.0 / $of : max(0.1, min(99.9, round($v * 100 / $of, 1)));
    }

    /** «٠٪» و«١٠٠٪» لما هو كذلك تماماً */
    private static function share(int $v, int $of): int
    {
        return $v === 0 || $v === $of ? intdiv($v * 100, $of) : max(1, min(99, (int) round($v * 100 / $of)));
    }
}
