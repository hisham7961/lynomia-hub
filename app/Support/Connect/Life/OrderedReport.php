<?php

namespace App\Support\Connect\Life;

use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * أين يقف تقريرٌ بدأ المزوّدُ يكتبه حين جرّب شخصٌ حساباً: من جرّب ثانيةً يسأل عن ذاك ولا يطلب آخر. مكانٌ في طابور، وليس فيه
 * ما سيقوله التقرير.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/OrderedReport.php
 */
final readonly class OrderedReport
{
    /** أطولُ ما يأخذه مزوّدٌ في كتابته */
    private const HOURS = 24;

    public function __construct(private Cache $cache) {}

    /**
     * يُؤخذ ولا يبقى: فما نسيه المزوّدُ يُسأل عنه مرّةً ثمّ يُطلب من جديد.
     *
     * @param  list<int>  $right  صفوفُ الحقّ الذي طُلب به: حقٌّ آخرُ قد يكون لمتجرٍ آخر
     * @return array<string, mixed>|null
     */
    public function take(string $account, string $source, string $dataset, string $manifest, array $right): ?array
    {
        return $this->cache->pull(self::key([$account, $source, $dataset, $manifest, $right]));
    }

    /**
     * @param  list<int>  $right
     * @param  array<string, mixed>|null  $place
     */
    public function keep(string $account, string $source, string $dataset, string $manifest, array $right, ?array $place): void
    {
        if ($place !== null) $this->cache->put(self::key([$account, $source, $dataset, $manifest, $right]), $place, now()->addHours(self::HOURS));
    }

    /** @param  list<mixed>  $of */
    private static function key(array $of): string
    {
        return 'connect:ordered:'.hash('sha256', (string) json_encode($of));
    }
}
