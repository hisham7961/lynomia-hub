<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Chances. الفرصةُ نفسُها صفٌّ في `ideas`،
 * وهنا ورقةُ جدواها بنسخها، وما صارت إليه مرةً واحدة لكلِّ نوع.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('opportunity_papers')) {
            Schema::create('opportunity_papers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('idea_id');
                $t->uuid('company_id');
                $t->unsignedInteger('version');
                $t->string('currency', 3)->nullable();
                $t->unsignedInteger('months')->nullable();
                $t->decimal('gain_low', 20, 3)->nullable();           // ما يدرّه في أقلِّ تقدير
                $t->decimal('cost_high', 20, 3)->nullable();          // وما يكلّفه في أكثر تقدير
                $t->string('figures_from', 300)->nullable();          // من أين جاء الرقمان
                $t->string('serves', 10)->nullable();                 // goal · none
                $t->uuid('objective_id')->nullable();
                $t->string('risk', 300)->nullable();
                $t->string('risk_likelihood', 10)->nullable();
                $t->string('risk_effect', 10)->nullable();
                $t->text('known')->nullable();
                $t->text('unknown')->nullable();
                $t->text('find_out')->nullable();                     // كيف نعرف ما لا نعرفه
                $t->uuid('written_by')->nullable();
                $t->timestamps();

                $t->unique(['idea_id', 'version'], 'opportunity_papers_once');
                $t->index(['company_id', 'idea_id'], 'opportunity_papers_company_idx');
            });
        }

        if (! Schema::hasTable('opportunity_links')) {
            Schema::create('opportunity_links', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('idea_id');
                $t->string('kind', 12);                               // initiative · decision
                $t->uuid('plan_id')->nullable();
                $t->uuid('target_id');                                // مفتاحُ المبادرة أو معرّفُ القرار
                $t->uuid('made_by')->nullable();
                $t->timestamps();

                $t->unique(['idea_id', 'kind'], 'opportunity_links_once');
                $t->index(['target_id'], 'opportunity_links_target_idx');
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
