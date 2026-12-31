<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ضرائبُ كيانٍ كما سمّاها إنسان، وما كُتب في كلِّ فترةٍ منها: ما استحقّ وما قُدِّم وما دُفع وما خُصّص */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('entity_taxes')) Schema::create('entity_taxes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legal_entity_id')->index();
            $t->string('name', 200);
            $t->string('authority', 200)->nullable();
            $t->string('currency', 3);
            $t->longText('accounts');                 // حساباتُها في الدفاتر: مصدرٌ:رقم
            $t->uuid('made_by');
            $t->uuid('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
        });
        if (! Schema::hasTable('entity_tax_records')) Schema::create('entity_tax_records', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('tax_id')->index();
            $t->string('kind', 20);
            $t->date('from_day');
            $t->date('to_day');
            $t->date('on_day');                       // آخرُ موعدٍ للمستحقّ، ويومُ التقديم أو الدفع أو التخصيص
            $t->string('amount', 40)->nullable();     // نصٌّ عشريّ. فراغُه: إقرارٌ لم يُكتب مبلغُه
            $t->string('source', 500);
            $t->uuid('document_id')->nullable();
            $t->uuid('made_by');
            $t->string('live_key', 120)->nullable()->unique('entity_tax_record_live');   // واحدٌ لكلِّ فترةٍ إلا الدفعات
            $t->uuid('withdrawn_by')->nullable();
            $t->timestamp('withdrawn_at')->nullable();
            $t->string('withdraw_reason', 300)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
