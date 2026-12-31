<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** الضريبةُ ومجموعتُها على سطر الدفتر كما كتبها أودو (B-020). null: السطرُ ليس سطرَ ضريبة، أو لم يُعَد استيرادُه بعد */
return new class extends Migration
{
    private const COLUMNS = ['tax_odoo_id', 'tax_name', 'tax_group_odoo_id', 'tax_group_name'];

    public function up(): void
    {
        if (! Schema::hasTable('odoo_ledger_lines') || Schema::hasColumn('odoo_ledger_lines', 'tax_odoo_id')) return;
        Schema::table('odoo_ledger_lines', function (Blueprint $t) {
            $t->unsignedBigInteger('tax_odoo_id')->nullable();
            $t->string('tax_name', 190)->nullable();
            $t->unsignedBigInteger('tax_group_odoo_id')->nullable();
            $t->string('tax_group_name', 190)->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('odoo_ledger_lines', 'tax_odoo_id')) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->dropColumn(self::COLUMNS));
    }
};
