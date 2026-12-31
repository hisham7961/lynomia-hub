<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations/{2027_01_02_090000,2027_03_28_090000}
 *
 * المحضرُ وحدةُ سجلٍّ (`acts`)، وما دُفع من أرباحٍ وُزّعت به سطورٌ: مستندُ صرفٍ قائمٌ يُقرأ مبلغُه منه، أو مبلغٌ بمرجعه.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legal_acts')) Schema::create('legal_acts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('title', 300);
            $t->uuid('company_id')->nullable();
            $t->string('kind', 40)->nullable();
            $t->string('body', 60)->nullable();
            $t->string('minute_no', 120)->nullable();
            $t->date('decided_on')->nullable();
            $t->date('effective_on')->nullable();
            $t->text('attended')->nullable();
            $t->text('resolution')->nullable();
            $t->uuid('document_id')->nullable()->index();
            $t->uuid('meeting_id')->nullable()->index();
            $t->uuid('decision_id')->nullable()->index();
            $t->decimal('amount', 18, 3)->nullable();             // لتوزيع الأرباح وحدَه
            $t->string('currency', 20)->nullable();
            $t->string('status', 60)->nullable()->index();
            $t->text('notes')->nullable();
            // من اعتمده ومتى، وبصمةُ الورقة التي اعتُمد عليها
            $t->uuid('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->string('approved_paper', 64)->nullable();
            $t->uuid('cancelled_by')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->string('cancel_reason', 500)->nullable();
            $t->json('tags')->nullable();
            $t->json('custom')->nullable();
            $t->json('meta')->nullable();
            $t->integer('version')->default(1);
            $t->boolean('archived')->default(false);
            $t->uuid('created_by')->nullable()->index();
            $t->uuid('updated_by')->nullable();
            $t->index(['company_id', 'decided_on'], 'legal_acts_company_idx');
            $t->timestamps();
            $t->softDeletes();
        });

        if (! Schema::hasTable('legal_dividend_payments')) Schema::create('legal_dividend_payments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legal_act_id');
            $t->uuid('holding_id');                               // حصّةُ المالك في `legal_entity_facts`
            $t->uuid('fin_document_id')->nullable();
            // المستندُ نفسُه ما دام السطرُ قائماً، ثم فراغ: مستندٌ واحدٌ لدفعةٍ واحدة
            $t->uuid('live_key')->nullable()->unique('legal_dividend_payments_live');
            $t->decimal('amount', 18, 3)->nullable();             // لما كُتب بلا مستندٍ في النظام وحدَه، بعملة المحضر
            $t->date('paid_on')->nullable();
            $t->string('reference', 120)->nullable();
            $t->uuid('created_by')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->uuid('removed_by')->nullable();
            $t->string('removed_reason', 300)->nullable();
            $t->index(['legal_act_id', 'removed_at'], 'legal_dividend_payments_act_idx');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
