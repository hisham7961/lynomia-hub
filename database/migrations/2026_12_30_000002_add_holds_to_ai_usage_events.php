<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * دفترُ الذكاء يحفظ **كلَّ** الحجوزات وتقديرَ المحاولة (إضافيّ).
 *
 * كان يحفظ حجزَ أوّلِ ميزانيّةٍ وحدَه، فعمليّةٌ تموت وعليها ثلاثٌ تترك اثنتين محجوزتين بلا نهاية.
 * والأعمدةُ القديمة (`budget_id`/`period_key`/`reserved_micro`) باقيةٌ لصفوفٍ كُتبت قبل هذه.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage_events', function (Blueprint $t) {
            if (! Schema::hasColumn('ai_usage_events', 'holds')) $t->json('holds')->nullable();
            if (! Schema::hasColumn('ai_usage_events', 'estimate_micro')) $t->bigInteger('estimate_micro')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_events', fn (Blueprint $t) => $t->dropColumn(['holds', 'estimate_micro']));
    }
};
