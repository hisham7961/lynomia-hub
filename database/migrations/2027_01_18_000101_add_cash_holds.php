<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** نقدٌ في الدفاتر لا يُصرف: رهنٌ أو ضمانٌ أو مالُ عميل، من متى وإلى متى. بعملة الدفتر */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cash_holds')) return;
        Schema::create('cash_holds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->decimal('amount', 16, 3);
            $t->string('currency', 3);
            $t->string('reason', 20);
            $t->string('note', 300);
            $t->date('from_day');
            $t->date('until_day')->nullable();                    // آخرُ يومٍ محجوز
            $t->uuid('written_by')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'ended_at'], 'cash_holds_company_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_holds');
    }
};
