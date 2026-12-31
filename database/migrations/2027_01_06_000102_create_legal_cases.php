<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_01_18_090000
 *
 * القضيةُ وحدةُ سجلٍّ (`cases`)، وكلفتُها سطورٌ: مستندٌ ماليٌّ قائمٌ يُقرأ مبلغُه منه، أو ما دُفع بلا مستند.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legal_cases')) Schema::create('legal_cases', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('title', 300);
            $t->uuid('company_id')->nullable();
            $t->string('kind', 40)->nullable();
            $t->string('stance', 40)->nullable();
            $t->string('forum', 40)->nullable();
            $t->string('authority', 200)->nullable();
            $t->string('case_no', 120)->nullable();
            $t->string('opponent', 200)->nullable();
            $t->uuid('about_id')->nullable()->index();
            $t->uuid('lawyer_id')->nullable()->index();
            $t->uuid('owner_id')->nullable()->index();
            $t->decimal('claimed', 18, 3)->nullable();
            $t->string('currency', 20)->nullable();
            $t->string('status', 60)->nullable()->index();
            $t->date('filed_on')->nullable();
            $t->date('next_hearing')->nullable()->index();
            $t->date('step_by')->nullable()->index();
            $t->date('decided_on')->nullable();
            $t->string('outcome', 40)->nullable();
            $t->text('decision')->nullable();
            $t->text('summary')->nullable();
            $t->text('notes')->nullable();
            $t->json('tags')->nullable();
            $t->json('custom')->nullable();
            $t->json('meta')->nullable();
            $t->integer('version')->default(1);
            $t->boolean('archived')->default(false);
            $t->uuid('created_by')->nullable()->index();
            $t->uuid('updated_by')->nullable();
            $t->index(['company_id', 'status'], 'legal_cases_company_idx');
            $t->timestamps();
            $t->softDeletes();
        });

        if (! Schema::hasTable('legal_case_costs')) Schema::create('legal_case_costs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legal_case_id');
            $t->string('kind', 40);
            $t->uuid('fin_document_id')->nullable();
            // المستندُ نفسُه ما دام السطرُ قائماً، ثم فراغ: مستندٌ واحدٌ في قضيةٍ واحدة
            $t->uuid('live_key')->nullable()->unique('legal_case_costs_live');
            $t->decimal('amount', 18, 3)->nullable();            // لما دُفع بلا مستند وحدَه
            $t->string('currency', 20)->nullable();
            $t->date('spent_on')->nullable();
            $t->string('note', 300)->nullable();
            $t->boolean('stands_apart')->default(false);         // قال كاتبُه إنه غيرُ سطرٍ يشبهه
            $t->uuid('created_by')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->uuid('removed_by')->nullable();
            $t->string('removed_reason', 300)->nullable();
            $t->index(['legal_case_id', 'removed_at'], 'legal_case_costs_case_idx');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
