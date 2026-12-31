<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تكلفةُ الوحدة على بند أمر البيع يومَ كُتب الأمر، بعملة الأمر وبوحدة البند (`purchase_price` من تطبيق «هامش المبيعات» في أودو).
 * null: لا يقولها أودو، أو لم يُعَد استيرادُ البند بعد (E-039).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('odoo_sales_order_lines') || Schema::hasColumn('odoo_sales_order_lines', 'unit_cost')) return;
        Schema::table('odoo_sales_order_lines', fn (Blueprint $t) => $t->decimal('unit_cost', 20, 6)->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('odoo_sales_order_lines', 'unit_cost')) Schema::table('odoo_sales_order_lines', fn (Blueprint $t) => $t->dropColumn('unit_cost'));
    }
};
