<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-012) جولةٌ بدأها مسارٌ: أيُّ مسار، وإلى أين قُرئ سجلُّه `flow_runs`. الأحداثُ نفسُها لا تُنسخ */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ai_runs') && ! Schema::hasColumn('ai_runs', 'flow_id')) Schema::table('ai_runs', function (Blueprint $t) {
            $t->uuid('flow_id')->nullable()->index('ai_runs_flow_idx');
            $t->unsignedBigInteger('heard_until')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('ai_runs', 'flow_id')) Schema::table('ai_runs', function (Blueprint $t) {
            $t->dropIndex('ai_runs_flow_idx');
            $t->dropColumn(['flow_id', 'heard_until']);
        });
    }
};
