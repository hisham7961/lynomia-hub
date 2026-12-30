<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** فهارسُ مغطِّيةٌ لأرقام المبيعات: المجموعُ يُقرأ من الفهرس بلا زيارة كلِّ صفّ. إضافةٌ محضة */
return new class extends Migration
{
    private const INDEXES = [
        'odoo_sales_orders' => ['odoo_so_metrics', ['odoo_company_id', 'state', 'order_day', 'removed_at', 'currency_code', 'connection_id']],
        'odoo_invoices' => ['odoo_inv_metrics', ['odoo_company_id', 'state', 'move_type', 'invoice_day', 'removed_at', 'currency_code', 'connection_id', 'amount_untaxed']],
        'odoo_sales_order_lines' => ['odoo_sol_metrics', ['order_id', 'removed_at', 'display_type', 'product_odoo_id', 'price_subtotal']],
        'odoo_invoice_lines' => ['odoo_inl_metrics', ['invoice_id', 'removed_at', 'display_type', 'product_odoo_id', 'price_subtotal']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => [$name, $columns]) {
            if (! Schema::hasIndex($table, $name)) Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => [$name]) {
            if (Schema::hasIndex($table, $name)) Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
        }
    }
};
