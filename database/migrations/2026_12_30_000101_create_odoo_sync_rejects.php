<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **صفوفٌ وصلت ولم تُحفظ** — سطرٌ لم يصل أمرُه، أو سجلٌّ بلا عملة. تُمسك هنا برقمها وسببها وتُعاد محاولتُها
 * في كلِّ تشغيلة، فلا تضيع الصفحةُ بسببها ولا يتجاوزها المؤشّرُ صامتاً (عيبُ Premier P3). بلا قيمٍ من السجل.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('odoo_sync_rejects')) return;
        Schema::create('odoo_sync_rejects', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('connection_id');
            $t->string('entity', 40);
            $t->unsignedBigInteger('odoo_id');
            $t->string('code', 40);
            $t->unsignedInteger('attempts')->default(1);
            $t->dateTime('last_tried_at');
            $t->timestamps();
            $t->unique(['connection_id', 'entity', 'odoo_id'], 'odoo_reject_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odoo_sync_rejects');
    }
};
