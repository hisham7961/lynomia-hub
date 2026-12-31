<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما كتبه الخادمُ تحت تحليل المؤشّر: أرقامٌ لم نجدها في بياناته (C-045) */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('kpi_insights') || Schema::hasColumn('kpi_insights', 'notes')) return;
        Schema::table('kpi_insights', fn (Blueprint $t) => $t->json('notes')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasTable('kpi_insights') && Schema::hasColumn('kpi_insights', 'notes')) Schema::table('kpi_insights', fn (Blueprint $t) => $t->dropColumn('notes'));
    }
};
