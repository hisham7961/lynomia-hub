<?php

namespace App\Support\Metrics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** حداثةٌ محلّيّةٌ صغيرة من `odoo_sync_cursors` حتى يُربط بابُ فريق المصادر */
final class CursorFreshness implements SourceFreshness
{
    /** الكياناتُ التي يلزم اكتمالُها لكلِّ مجموعة */
    public const ENTITIES = [
        'sales' => ['sales_orders', 'sales_order_lines'],
        'invoices' => ['invoices', 'invoice_lines'],
    ];

    public function for(Collection $sources, string $entityGroup): array
    {
        $entities = self::ENTITIES[$entityGroup] ?? throw new \InvalidArgumentException("مجموعةُ استيرادٍ غيرُ معروفة: {$entityGroup}");
        $connections = $sources->pluck('connection_id')->unique()->values()->all();
        $rows = DB::table('odoo_sync_cursors')->whereIn('connection_id', $connections)->whereIn('entity', $entities)
            ->get(['complete_through_utc', 'first_completed_at', 'window_from_utc']);

        $done = $rows->whereNotNull('first_completed_at');
        if ($connections === [] || $done->count() < count($connections) * count($entities)) {
            return ['state' => 'never', 'complete_through' => null, 'first_completed_at' => null, 'since_day' => null];
        }
        $since = $rows->pluck('window_from_utc')->filter()->max();

        return [
            'state' => 'ok',
            'complete_through' => $rows->pluck('complete_through_utc')->contains(null) ? null : $rows->pluck('complete_through_utc')->min(),
            'first_completed_at' => $done->pluck('first_completed_at')->max(),
            'since_day' => $since === null ? null : self::firstWholeDay((string) $since),
        ];
    }

    /** نافذةٌ تبدأ وسطَ يومٍ: أوّلُ يومٍ كاملٍ هو التالي */
    private static function firstWholeDay(string $utc): string
    {
        $local = CarbonImmutable::parse($utc, 'UTC')->setTimezone(config('app.timezone'));

        return ($local->equalTo($local->startOfDay()) ? $local : $local->addDay())->toDateString();
    }
}
