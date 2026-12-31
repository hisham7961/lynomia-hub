<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-008) نتيجةُ تجربة موظفٍ رقميٍّ على تمارين محفوظة. والتجربةُ نفسُها لا تكتب شيئاً */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_trials')) Schema::create('ai_trials', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('deployment_id');
            $t->uuid('version_id');
            $t->uuid('company_id');
            $t->unsignedInteger('total');
            $t->unsignedInteger('passed');
            $t->longText('failed')->nullable();
            $t->char('set_digest', 64);
            $t->uuid('ran_by')->nullable();
            $t->timestamp('ran_at')->nullable();
            $t->timestamps();
            $t->index(['deployment_id', 'ran_at'], 'ai_trials_deployment_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_trials');
    }
};
