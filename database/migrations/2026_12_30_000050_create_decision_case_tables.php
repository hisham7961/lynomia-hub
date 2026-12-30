<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قضيةُ القرار خلف وحدة `decisions`: جولاتُه وخياراتُه ودليلُه وأوزانُ معاييره
 * (`App\Support\Insights\Decisions`). إضافيّةٌ فقط ولا تمسّ جدولاً قائماً.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('decision_rounds')) {
            Schema::create('decision_rounds', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('decision_id');
                $t->unsignedInteger('round')->default(1);
                $t->string('state', 12)->default('draft');            // draft · agreed · judged · replaced
                // ما تُقاس عليه الخيارات
                $t->string('currency', 20)->nullable();
                $t->decimal('cash_available', 18, 3)->nullable();
                $t->uuid('chosen_option_id')->nullable();
                $t->text('chosen_why')->nullable();
                // المتوقَّع، ويُجمَّد بالاعتماد
                $t->string('measure', 200)->nullable();
                $t->string('measure_unit', 40)->nullable();
                $t->decimal('before_value', 18, 3)->nullable();
                $t->decimal('expected_value', 18, 3)->nullable();
                $t->boolean('higher_is_better')->default(true);
                $t->decimal('tolerance', 5, 2)->default(10);
                $t->date('review_on')->nullable();
                // ما كان حين اعتُمد
                $t->json('agreed')->nullable();                       // {title, reason, weights, least, version, options}
                $t->uuid('agreed_by')->nullable();
                $t->timestamp('agreed_at')->nullable();
                // ما حدث
                $t->decimal('actual_value', 18, 3)->nullable();
                $t->string('outcome', 12)->nullable();                // as_expected · better · worse
                $t->text('outcome_note')->nullable();
                $t->uuid('outcome_by')->nullable();
                $t->timestamp('outcome_at')->nullable();
                $t->text('reopened_why')->nullable();
                $t->uuid('created_by')->nullable();
                $t->timestamps();

                $t->unique(['decision_id', 'round'], 'decision_rounds_once');
                $t->index(['state', 'review_on'], 'decision_rounds_due_idx');
            });
        }

        if (! Schema::hasTable('decision_options')) {
            Schema::create('decision_options', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('round_id');
                $t->unsignedInteger('pos')->default(0);
                $t->string('name', 200);
                $t->text('note')->nullable();
                $t->boolean('is_nothing')->default(false);
                $t->decimal('gain', 18, 3)->nullable();               // الصافي المتوقَّع خلال ١٢ شهراً
                $t->decimal('worst', 18, 3)->nullable();              // والصافي في الحالة السيئة
                $t->decimal('cash_need', 18, 3)->nullable();          // النقدُ اللازم عند أدنى نقطة
                $t->string('law', 20)->nullable();
                $t->string('goals', 20)->nullable();
                $t->string('ability', 20)->nullable();
                $t->string('reaction', 20)->nullable();
                $t->string('risk', 300)->nullable();
                $t->string('risk_likelihood', 10)->nullable();
                $t->string('risk_effect', 10)->nullable();
                $t->timestamps();

                $t->index(['round_id', 'pos'], 'decision_options_round_idx');
            });
        }

        if (! Schema::hasTable('evidence_links')) {
            Schema::create('evidence_links', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('module', 40);
                $t->uuid('record_id');
                $t->uuid('option_id')->nullable();
                $t->string('role', 12);                               // supports · contradicts · context
                $t->string('kind', 12);                               // record · public · statement · estimate
                $t->string('source_module', 40)->nullable();
                $t->uuid('source_id')->nullable();
                $t->string('source_field', 60)->nullable();
                $t->text('source_value')->nullable();                 // قيمةُ الحقل يومَ أُسند
                $t->text('statement')->nullable();
                $t->string('url', 500)->nullable();
                $t->date('seen_on')->nullable();
                $t->date('valid_until')->nullable();
                $t->string('digest', 64);
                $t->uuid('added_by')->nullable();
                $t->uuid('withdrawn_by')->nullable();
                $t->timestamp('withdrawn_at')->nullable();
                $t->timestamps();

                $t->unique(['module', 'record_id', 'digest'], 'evidence_links_once');
            });
        }

        if (! Schema::hasTable('score_weights')) {
            Schema::create('score_weights', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('model', 60);
                $t->unsignedInteger('version')->nullable();           // يأخذ رقمَه حين يُعتمد
                $t->unsignedInteger('base_version')->default(1);
                $t->string('state', 12)->default('proposed');         // proposed · in_force · refused
                $t->json('weights');
                $t->decimal('least_coverage', 5, 2)->default(60);
                $t->text('why');
                $t->uuid('proposed_by');
                $t->uuid('decided_by')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->timestamps();

                $t->unique(['model', 'version'], 'score_weights_version_once');
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
