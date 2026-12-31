<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما تعلّمناه من تحسينٍ انتهى أمرُه، ومن كتبه ومتى */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('improvements') || Schema::hasColumn('improvements', 'lesson')) return;
        Schema::table('improvements', function (Blueprint $t) {
            $t->string('lesson', 600)->nullable();
            $t->uuid('lesson_by')->nullable();
            $t->date('lesson_on')->nullable();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
