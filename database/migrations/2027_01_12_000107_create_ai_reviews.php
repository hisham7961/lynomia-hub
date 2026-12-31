<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-011) مراجعةُ إنسانٍ مستقلٍّ لمسودة، ومكتبٌ لا تُقبل مسوداتُه بلاها (مطفأٌ أصلاً)، ونوعُ العيب في مسودةٍ أُعيدت */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_reviews')) Schema::create('ai_reviews', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('run_id')->unique('ai_reviews_run_uq');
            $t->uuid('deployment_id');
            $t->uuid('company_id');
            $t->string('verdict', 12);
            $t->string('fault', 12)->nullable();
            $t->string('note', 1000)->nullable();
            $t->uuid('reviewer_id');
            $t->timestamp('reviewed_at')->nullable();
            $t->timestamps();
            $t->index(['deployment_id', 'reviewed_at'], 'ai_reviews_deployment_idx');
        });
        if (Schema::hasTable('ai_offices') && ! Schema::hasColumn('ai_offices', 'needs_review')) Schema::table('ai_offices', fn (Blueprint $t) => $t->boolean('needs_review')->default(false));
        if (Schema::hasTable('ai_runs') && ! Schema::hasColumn('ai_runs', 'fault')) Schema::table('ai_runs', fn (Blueprint $t) => $t->string('fault', 12)->nullable());
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_reviews');
        if (Schema::hasColumn('ai_offices', 'needs_review')) Schema::table('ai_offices', fn (Blueprint $t) => $t->dropColumn('needs_review'));
        if (Schema::hasColumn('ai_runs', 'fault')) Schema::table('ai_runs', fn (Blueprint $t) => $t->dropColumn('fault'));
    }
};
