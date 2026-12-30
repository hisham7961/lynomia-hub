<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * وحدةُ القياس على الصنف والبند، وجدولُ الوحدات بأحجامها. وعلى الأمر مجموعُ بنوده (`lines_subtotal`): يملؤه الاستيراد
 * مع كلِّ بندٍ يتبدّل، فتُقرأ مبيعاتُ العميل من فهرس الأوامر بلا ضمِّ البنود. إضافةٌ محضة، والقائمُ يُملأ هنا مرّة.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'odoo_products' => ['uom_odoo_id', 'uom_name'], 'odoo_sales_order_lines' => ['uom_odoo_id'],
        'odoo_purchase_order_lines' => ['uom_odoo_id'], 'odoo_sales_orders' => ['lines_subtotal'],
    ];

    /** يحلّ محلَّ `odoo_so_customers` و`odoo_sol_quantity`: الأعمدةُ نفسُها ومعها الجديد */
    private const INDEXES = [
        ['odoo_sales_orders', 'odoo_so_customer_sums', ['odoo_company_id', 'state', 'order_day', 'removed_at', 'currency_code', 'connection_id', 'partner_odoo_id', 'lines_subtotal'], 'odoo_so_customers'],
        ['odoo_sales_order_lines', 'odoo_sol_units', ['order_id', 'removed_at', 'display_type', 'product_odoo_id', 'uom_odoo_id', 'quantity'], 'odoo_sol_quantity'],
        ['odoo_sales_order_lines', 'odoo_sol_product', ['product_odoo_id', 'connection_id', 'removed_at', 'display_type', 'order_id'], null],   // أبيع الصنفُ قبل يومٍ بعينه؟
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $c) {
                if (Schema::hasColumn($table, $c)) continue;
                Schema::table($table, fn (Blueprint $t) => match ($c) {
                    'uom_name' => $t->string($c, 120)->nullable(),
                    'lines_subtotal' => $t->decimal($c, 20, 6)->nullable(),
                    default => $t->unsignedBigInteger($c)->nullable(),
                });
            }
        }
        if (! Schema::hasTable('odoo_uoms')) {
            Schema::create('odoo_uoms', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('connection_id');
                $t->unsignedBigInteger('odoo_id');
                $t->string('name', 120);
                $t->string('family', 40)->nullable();      // ما يُحوَّل بعضُه إلى بعض
                $t->decimal('size', 24, 10)->nullable();   // كم وحدةً مرجعيّةً فيها
                $t->dateTime('source_write_utc')->nullable();
                $t->dateTime('synced_at')->nullable();
                $t->dateTime('removed_at')->nullable();
                $t->unsignedSmallInteger('transform_version')->default(1);
                $t->timestamps();
                $t->unique(['connection_id', 'odoo_id']);
            });
        }
        foreach (self::INDEXES as [$table, $name, $columns, $old]) {
            if (! Schema::hasIndex($table, $name)) Schema::table($table, fn (Blueprint $t) => $t->index($columns, $name));
            if ($old !== null && Schema::hasIndex($table, $old)) Schema::table($table, fn (Blueprint $t) => $t->dropIndex($old));
        }
        DB::table('odoo_sales_orders')->whereNull('lines_subtotal')->update(['lines_subtotal' => DB::raw(\App\Support\Sources\Odoo\OrderTotals::sum())]);
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $name, $columns, $old]) {
            if ($old !== null && ! Schema::hasIndex($table, $old)) Schema::table($table, fn (Blueprint $t) => $t->index(array_values(array_diff($columns, ['lines_subtotal', 'uom_odoo_id'])), $old));
            if (Schema::hasIndex($table, $name)) Schema::table($table, fn (Blueprint $t) => $t->dropIndex($name));
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $c) if (Schema::hasColumn($table, $c)) Schema::table($table, fn (Blueprint $t) => $t->dropColumn($c));
        }
        Schema::dropIfExists('odoo_uoms');
    }
};
