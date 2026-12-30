<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations (strategy_plans وما حولها)، بلا جداول تكرّر سجلّات Hub:
 * الهدفُ في `objectives`، والمشروعُ في `projects`، والقرارُ في `decisions`، والدليلُ في `evidence_links`.
 *
 * `key` في الأجزاء ثابتٌ من نسخةٍ إلى نسخة، فبه يُقرأ الفرق.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('strategic_plans')) Schema::create('strategic_plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->string('name', 200);
            $t->string('state', 12)->default('draft');            // draft · in_force · ended
            $t->text('ended_why')->nullable();
            $t->uuid('created_by')->nullable();
            $t->index(['company_id', 'state'], 'strategic_plans_company_idx');
            $t->timestamps();
        });

        if (! Schema::hasTable('strategic_plan_versions')) Schema::create('strategic_plan_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('plan_id');
            $t->unsignedInteger('version')->default(1);
            $t->unsignedInteger('base_version')->nullable();
            $t->string('state', 12)->default('draft');            // draft · waiting · in_force · replaced
            $t->date('starts_on');
            $t->date('ends_on');
            $t->uuid('owner_id')->nullable();
            $t->text('aim')->nullable();                          // إلى أين
            $t->text('because')->nullable();                      // لماذا نسخةٌ جديدة
            $t->text('trade_off')->nullable();                    // وما الذي نتركه لأجلها
            $t->json('writers')->nullable();                      // من كتب فيها، فلا يعتمدها
            $t->uuid('submitted_by')->nullable();
            $t->timestamp('submitted_at')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->text('decided_note')->nullable();
            $t->unique(['plan_id', 'version'], 'strategic_plan_versions_once');
            $t->timestamps();
        });

        if (! Schema::hasTable('strategic_points')) Schema::create('strategic_points', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('version_id');
            $t->uuid('key');
            $t->unsignedInteger('pos')->default(0);
            $t->string('kind', 8);                                // swot · pestle
            $t->string('place', 16);
            $t->text('text');
            $t->boolean('suggested')->default(false);             // مسودةٌ من الذكاء لم يقبلها إنسان
            $t->uuid('accepted_by')->nullable();
            $t->boolean('by_ai')->default(false);
            $t->unique(['version_id', 'key'], 'strategic_points_once');
            $t->timestamps();
        });

        if (! Schema::hasTable('strategic_goals')) Schema::create('strategic_goals', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('version_id');
            $t->uuid('key');
            $t->unsignedInteger('pos')->default(0);
            $t->uuid('objective_id');
            $t->text('why')->nullable();
            $t->json('pinned')->nullable();                       // الهدفُ ونتائجُه كما كانت يومَ أُرسلت النسخة
            $t->unique(['version_id', 'objective_id'], 'strategic_goals_objective_once');
            $t->unique(['version_id', 'key'], 'strategic_goals_once');
            $t->timestamps();
        });

        if (! Schema::hasTable('strategic_measures')) Schema::create('strategic_measures', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('version_id');
            $t->uuid('key');
            $t->unsignedInteger('pos')->default(0);
            $t->string('metric', 60);
            $t->string('span', 8)->default('plan');             // plan · month
            $t->decimal('target', 20, 3);
            $t->string('currency', 3);
            $t->text('why')->nullable();
            $t->unique(['version_id', 'key'], 'strategic_measures_once');
            $t->timestamps();
        });

        if (! Schema::hasTable('strategic_initiatives')) Schema::create('strategic_initiatives', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('version_id');
            $t->uuid('key');
            $t->unsignedInteger('pos')->default(0);
            $t->string('name', 200);
            $t->text('what')->nullable();
            $t->uuid('person_id')->nullable();
            $t->date('starts_on')->nullable();
            $t->date('due_on')->nullable();
            $t->json('goals')->nullable();                        // مفاتيحُ الأهداف التي تخدمها
            $t->decimal('budget', 20, 3)->nullable();
            $t->string('currency', 3)->nullable();
            $t->unique(['version_id', 'key'], 'strategic_initiatives_once');
            $t->timestamps();
        });

        // المبادرةُ ومشروعُها خارجَ النسخة: المعتمدةُ مغلقة، والمشروعُ يأتي بعدها
        if (! Schema::hasTable('strategic_initiative_projects')) Schema::create('strategic_initiative_projects', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('plan_id');
            $t->uuid('initiative_key');
            $t->uuid('project_id')->nullable();
            $t->string('state', 10)->default('asked');            // asked · linked · refused
            $t->uuid('asked_by');
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->text('note')->nullable();
            $t->unique(['plan_id', 'initiative_key'], 'strategic_initiative_projects_once');
            $t->timestamps();
        });

        if (! Schema::hasTable('strategic_reviews')) Schema::create('strategic_reviews', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('plan_id');
            $t->uuid('version_id');
            $t->date('on_day');
            $t->longText('lines');                                // الأرقامُ كما كانت يومَها، ولا تُعاد
            $t->text('note')->nullable();
            $t->date('next_on')->nullable();
            $t->uuid('decision_id')->nullable();
            $t->uuid('reviewed_by');
            $t->unique(['plan_id', 'on_day'], 'strategic_reviews_once_a_day');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
