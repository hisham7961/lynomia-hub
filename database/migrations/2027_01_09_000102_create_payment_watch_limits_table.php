<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** حدُّ «الدفعة الكبيرة» لكلِّ شركة، يكتبه المالك (D-043) */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payment_watch_limits')) return;
        Schema::create('payment_watch_limits', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id')->unique('payment_watch_limits_company');
            $t->decimal('amount', 16, 3);
            $t->string('currency', 3);
            $t->uuid('set_by')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_watch_limits');
    }
};
