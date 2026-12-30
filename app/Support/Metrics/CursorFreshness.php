<?php

namespace App\Support\Metrics;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * حداثةٌ محلّيّةٌ صغيرة من `odoo_sync_cursors` حتى يُربط `Sources\MirrorFreshness`: المفرداتُ والدلالاتُ نفسُها.
 * و`window_from_utc` ليس بدايةَ التغطية بل نافذةُ الدورة الجارية، فلا يُقرأ هنا.
 */
final class CursorFreshness implements SourceFreshness
{
    /** الكياناتُ التي يلزم اكتمالُها لكلِّ مجموعة */
    public const ENTITIES = [
        'orders' => ['orders', 'order_lines'],
        'invoices' => ['invoices', 'invoice_lines'],
    ];

    public function for(Collection $sources, string $entityGroup): array
    {
        $entities = self::ENTITIES[$entityGroup] ?? throw new \InvalidArgumentException("مجموعةُ استيرادٍ غيرُ معروفة: {$entityGroup}");
        $none = ['state' => 'none', 'complete_through' => null, 'first_completed_at' => null, 'since_day' => null];
        if ($sources->isEmpty()) return $none;

        $connections = $sources->pluck('connection_id')->unique()->values()->all();
        $done = DB::table('odoo_sync_cursors')->whereIn('connection_id', $connections)->whereIn('entity', $entities)
            ->whereNotNull('first_completed_at')->whereNotNull('complete_through_utc')->get(['complete_through_utc', 'first_completed_at']);
        if ($done->count() < count($connections) * count($entities)) return ['state' => 'never'] + $none;

        return [
            'state' => 'ok',
            'complete_through' => CarbonImmutable::parse((string) $done->min('complete_through_utc'), 'UTC'),
            'first_completed_at' => (string) $done->max('first_completed_at'),
            'since_day' => self::firstDay($sources->pluck('id')->all(), $entityGroup),
        ];
    }

    /** أوّلُ يومٍ له مستندٌ يدخل المؤشّر: ما قبله غيرُ متاحٍ لا صفر */
    private static function firstDay(array $sourceIds, string $group): ?string
    {
        $q = DB::table($group === 'orders' ? 'odoo_sales_orders' : 'odoo_invoices')->whereIn('odoo_company_id', $sourceIds)->whereNull('removed_at');
        $day = $group === 'orders' ? $q->whereIn('state', ['sale', 'done'])->min('order_day')
            : $q->whereIn('move_type', ['out_invoice', 'out_refund'])->where('state', 'posted')->min('invoice_day');

        return $day === null ? null : substr((string) $day, 0, 10);
    }
}
