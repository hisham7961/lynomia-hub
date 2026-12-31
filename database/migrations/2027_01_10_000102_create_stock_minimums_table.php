<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (C-033) الحدُّ الأدنى الذي كتبه إنسانٌ لصنفٍ من مخزون أودو، بوحدة الصنف. لا صفَّ يعني لم يُكتب حدّ */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('stock_minimums')) return;
        Schema::create('stock_minimums', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connection_id');
            $t->unsignedBigInteger('product_odoo_id');
            $t->decimal('quantity', 18, 4);
            $t->uuid('set_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'connection_id', 'product_odoo_id'], 'stock_minimums_item');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_minimums');
    }
};
