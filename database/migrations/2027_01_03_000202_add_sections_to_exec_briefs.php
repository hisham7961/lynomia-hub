<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** أقسامُ الموجز المحسوبة (`BriefSections`) مع بنوده، وفيها ما تعذّرت قراءتُه. إضافيّةٌ فقط */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('exec_briefs') || Schema::hasColumn('exec_briefs', 'sections')) return;
        Schema::table('exec_briefs', fn (Blueprint $t) => $t->json('sections')->nullable());
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md) — لا هدمَ في الرجوع
    }
};
