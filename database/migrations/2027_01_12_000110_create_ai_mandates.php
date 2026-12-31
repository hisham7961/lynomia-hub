<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-034) تفويضُ المالك لموظفٍ رقميٍّ لا يعمل بلاه: لأيِّ شيءٍ وإلى متى وكم جولة. يُسحب في الحال ولا يُعدَّل */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_mandates')) Schema::create('ai_mandates', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('deployment_id');
            $t->uuid('version_id');
            $t->uuid('company_id');
            $t->string('goal', 1000);
            $t->unsignedInteger('rounds');
            $t->date('ends_on');
            $t->uuid('written_by')->nullable();
            $t->timestamp('written_at')->nullable();
            $t->uuid('withdrawn_by')->nullable();
            $t->timestamp('withdrawn_at')->nullable();
            $t->string('withdrawn_why', 300)->nullable();
            $t->timestamps();
            $t->index(['deployment_id', 'withdrawn_at'], 'ai_mandates_deployment_idx');
        });
        if (Schema::hasTable('ai_runs') && ! Schema::hasColumn('ai_runs', 'mandate_id')) Schema::table('ai_runs', function (Blueprint $t) {
            $t->uuid('mandate_id')->nullable();
            $t->index('mandate_id', 'ai_runs_mandate_idx');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('ai_runs', 'mandate_id')) Schema::table('ai_runs', function (Blueprint $t) {
            $t->dropIndex('ai_runs_mandate_idx');
            $t->dropColumn('mandate_id');
        });
        Schema::dropIfExists('ai_mandates');
    }
};
