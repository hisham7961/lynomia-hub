<?php

namespace App\Support\Finance;

/** بطاقاتُ هذا الشهر في التقرير المالي: ما تجمعه كلُّ واحدة، والقائمةُ التي تفتحها (`?month=`) بالشرط نفسِه */
final class MonthCards
{
    /** البطاقةُ ⇒ [اسمُها، أنواعُها] */
    public const PARTS = [
        'billed' => ['فواتير المبيعات هذا الشهر', ['فاتورة مبيعات']],
        'got' => ['دفعات واردة هذا الشهر', ['دفعة واردة']],
        'owed' => ['مصروفات وفواتير مشتريات هذا الشهر', ['مصروف', 'فاتورة مشتريات']],
        'sent' => ['دفعات صادرة هذا الشهر', ['دفعة صادرة']],
    ];

    /** ما يُعرف من القائمة لو حُجب واحدٌ منها */
    public const READS = ['kind', 'state', 'date'];

    public static function since(): string
    {
        return now()->startOfMonth()->toDateString();
    }

    public static function narrow($q, string $part)
    {
        return hub_fin_not_dead($q)->whereIn('kind', self::PARTS[$part][1])->where('date', '>=', self::since());
    }
}
