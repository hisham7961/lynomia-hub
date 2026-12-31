<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ما يربط مرآةَ أودو بمتجرٍ بلا ظنّ: رقمُ طلب العميل على الأمر (`client_order_ref`)، وباركودُ الصنف.
 *
 * والرقمُ يُحفظ كما يُقارَن (بلا `#` وبأحرفٍ صغيرة، `Plain::number`) وبترتيبٍ حرفيّ: فهرسٌ واحدٌ يجده. إضافةٌ محضة، ويملؤها
 * الاستيرادُ التالي حين يعيد قراءةَ الأوامر والأصناف مرّة (`ReadModels` رفع نسختيهما).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('odoo_sales_orders', 'client_ref')) Schema::table('odoo_sales_orders', function (Blueprint $t) {
            $column = $t->string('client_ref', 120)->nullable();
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $column->collation('utf8mb4_bin');
        });
        if (! Schema::hasIndex('odoo_sales_orders', 'odoo_so_client_ref')) Schema::table('odoo_sales_orders', fn (Blueprint $t) => $t->index(['odoo_company_id', 'client_ref'], 'odoo_so_client_ref'));
        if (! Schema::hasColumn('odoo_products', 'barcode')) Schema::table('odoo_products', fn (Blueprint $t) => $t->string('barcode', 64)->nullable());
    }

    public function down(): void
    {
        if (Schema::hasIndex('odoo_sales_orders', 'odoo_so_client_ref')) Schema::table('odoo_sales_orders', fn (Blueprint $t) => $t->dropIndex('odoo_so_client_ref'));
        if (Schema::hasColumn('odoo_sales_orders', 'client_ref')) Schema::table('odoo_sales_orders', fn (Blueprint $t) => $t->dropColumn('client_ref'));
        if (Schema::hasColumn('odoo_products', 'barcode')) Schema::table('odoo_products', fn (Blueprint $t) => $t->dropColumn('barcode'));
    }
};
