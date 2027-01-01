<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** أين تريد شركةٌ أن تضع مالاً، وكم يلزم وكم يعود كما قدّره صاحبُه، وما قُرّر فيه */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('strategic_capital_options')) Schema::create('strategic_capital_options', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id')->index();
            $t->string('act', 20);
            $t->string('title', 200);
            $t->string('what', 1000)->nullable();
            $t->string('currency', 3);
            $t->string('need', 40);                   // نصٌّ عشريّ
            $t->string('yearly_return', 40)->nullable();   // فراغُه: لا يُعرف
            $t->string('basis', 20);                  // مؤكَّدٌ أم تقدير
            $t->string('source', 500);                // من أين جاء الرقمان
            $t->string('module', 40)->nullable();
            $t->uuid('record_id')->nullable();
            $t->string('state', 20)->default('open');
            $t->uuid('made_by');
            $t->uuid('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('close_reason', 500)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
