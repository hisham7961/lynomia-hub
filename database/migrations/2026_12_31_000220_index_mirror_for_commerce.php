<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** فهارسُ لأرقام العملاء والمخزون والاشتراكات: القراءةُ من الفهرس بلا زيارة كلِّ أمر. إضافةٌ محضة */
return new class extends Migration
{
    private const INDEXES = [
        ['odoo_sales_orders', 'odoo_so_customers', ['odoo_company_id', 'state', 'order_day', 'removed_at', 'currency_code', 'connection_id', 'partner_odoo_id']],
        ['odoo_sales_orders', 'odoo_so_subscriptions', ['odoo_company_id', 'is_subscription', 'subscription_state', 'state']],
        ['odoo_sales_order_lines', 'odoo_sol_quantity', ['order_id', 'removed_at', 'display_type', 'product_odoo_id', 'quantity']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $name, $columns]) {
            if (! Schema::hasIndex($table, $name)) Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $name]) {
            if (Schema::hasIndex($table, $name)) Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
        }
    }
};
