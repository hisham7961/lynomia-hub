<?php

namespace App\Support\Sources\Odoo;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * **`lines_subtotal` = مجموعُ بنود الأمر الحيّة عندنا**، يُعاد حسابُه في معاملة كلِّ تبدّلٍ في بنوده. وnull = لم يُحسب،
 * فيُقرأ الرقمُ من البنود (`SalesFacts`): لا يُعرض مجموعٌ ناقص.
 */
final class OrderTotals
{
    public static function sum(): string
    {
        $lite = DB::connection()->getDriverName() === 'sqlite';   // جمعُه عائم، فتُجمع أجزاءُ المليون

        return '(select coalesce(' . ($lite ? 'sum(cast(round(l.price_subtotal * 1000000) as integer)) / 1000000.0' : 'sum(l.price_subtotal)') . ", 0) from odoo_sales_order_lines l
            where l.order_id = odoo_sales_orders.id and l.removed_at is null and (l.display_type is null or l.display_type in ('', 'product')))";
    }

    /** @param Builder $orders من `odoo_sales_orders` بلا اسمٍ مستعار */
    public static function refresh(Builder $orders): void
    {
        $orders->update(['lines_subtotal' => DB::raw(self::sum())]);
    }

    /** أوامرُ بنودٍ تبدّلت @param list<string> $orderIds */
    public static function of(array $orderIds): void
    {
        foreach (array_chunk(array_values(array_unique($orderIds)), 500) as $ids) self::refresh(DB::table('odoo_sales_orders')->whereIn('id', $ids));
    }
}
