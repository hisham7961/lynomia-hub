<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما اتّفقت عليه شركتان من شركاتنا: من يقدّم ومن يتلقّى، ومدّتُه، وأساسُ سعره، ومستندُه */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('intercompany_arrangements')) Schema::create('intercompany_arrangements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('provider_id')->index();
            $t->uuid('receiver_id')->index();
            $t->string('kind', 20);
            $t->string('title', 200);
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->string('price_kind', 20);
            $t->string('price_basis', 500);          // كيف حُدِّد السعر، كما كتبه صاحبُه
            $t->string('currency', 3)->nullable();
            $t->string('amount', 40)->nullable();    // نصٌّ عشريّ. فراغُه: لا مبلغَ ثابتاً
            $t->string('per', 10)->nullable();
            $t->uuid('document_id')->nullable();
            $t->string('note', 1000)->nullable();
            $t->uuid('made_by');
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 300)->nullable();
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
