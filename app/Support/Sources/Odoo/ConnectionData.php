<?php

namespace App\Support\Sources\Odoo;

use Illuminate\Support\Facades\DB;

/**
 * **ما استُورد من اتصالٍ واحد** — كلُّ جدولٍ يحمل `connection_id`، وعددُ ما فيه منه.
 *
 * القائمةُ واحدةٌ لمن يعدّ ولمن يمسح، ويقابلها اختبارٌ بجداول القاعدة: جدولٌ يُضاف غداً ويُنسى هنا يُسقطه.
 * والبنودُ قبل مستنداتها، والشركاتُ آخراً: انقطاعٌ في الوسط لا يترك بنداً بلا مستند.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Odoo/ConnectionRetention.php
 */
final class ConnectionData
{
    /** @var array<string, string> الجدولُ ⇒ ما فيه */
    public const TABLES = [
        'odoo_sales_order_lines' => 'بنود الأوامر', 'odoo_sales_orders' => 'أوامر البيع',
        'odoo_invoice_lines' => 'بنود الفواتير', 'odoo_invoices' => 'الفواتير والمرتجعات',
        'odoo_reconciles' => 'تسويات الدفتر', 'odoo_ledger_lines' => 'سطور الدفتر', 'odoo_payments' => 'الدفعات',
        'odoo_journals' => 'دفاتر اليوميّة', 'odoo_taxes' => 'الضرائب', 'odoo_accounts' => 'الحسابات',
        'odoo_purchase_order_lines' => 'بنود المشتريات', 'odoo_purchase_orders' => 'أوامر الشراء', 'odoo_stock_levels' => 'أرصدة المخزون',
        'odoo_products' => 'الأصناف', 'odoo_uoms' => 'وحدات القياس', 'odoo_partners' => 'أسماء العملاء والمورّدين',
        'odoo_checks' => 'نتائج المطابقة', 'odoo_sync_rejects' => 'سجلاتٌ لم تُحفظ', 'odoo_sync_runs' => 'سجلُّ التشغيل', 'odoo_sync_cursors' => 'مواضعُ الاستيراد',
        'odoo_companies' => 'الشركات',
    ];

    /** يحمل `connection_id` ولم يُستورد: كتبه أناس، فلا يُعدّ من بيانات المصدر ولا يمحوه مسحُها ولا إعادةُ استيرادها */
    public const WRITTEN = ['stock_minimums', 'books_account_kinds', 'intercompany_contacts', 'books_confirmed_choices', 'books_closing_balances'];

    /** أثرُ التشغيل لا بياناتُ المصدر: يُمسح معها، ولا يُعَدّ «بيانات» حين لا سواه */
    private const TRACES = ['odoo_sync_runs', 'odoo_sync_cursors', 'odoo_sync_rejects', 'odoo_checks'];

    /** هل استُورد منه شيءٌ أو رُبطت شركاتُه؟ */
    public static function any(string $connectionId): bool
    {
        foreach (array_reverse(array_keys(self::TABLES)) as $table) {
            if (! in_array($table, self::TRACES, true) && DB::table($table)->where('connection_id', $connectionId)->exists()) return true;
        }

        return false;
    }

    /**
     * ما فيه من كلِّ نوع، بلا الفارغ.
     *
     * @param  list<string>|null  $of  صفوفُ شركاتٍ من أودو: ما يخصّها وحدَها، بلا ما تشترك فيه شركاتُ الحساب (الأسماءُ ووحداتُ القياس)
     * @return array<string, int>
     */
    public static function counts(string $connectionId, ?array $of = null): array
    {
        $out = [];
        foreach (self::TABLES as $table => $label) {
            $whose = $table === 'odoo_companies' ? 'id' : 'odoo_company_id';
            if (in_array($table, self::TRACES, true) || $of !== null && ! hub_has_col($table, $whose)) continue;
            $n = DB::table($table)->where('connection_id', $connectionId)->when($of !== null, fn ($q) => $q->whereIn($whose, $of))->count();
            if ($n > 0) $out[$label] = $n;
        }

        return $out;
    }
}
