<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** بنودُ العقد بمقاطعها، وما رُبط بالعقد من فواتير. لا تُنسخ إليهما مبالغُ فاتورة ولا يُكتب في فاتورةٍ شيء */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('contract_terms')) Schema::create('contract_terms', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('contract_id');
            $t->string('kind', 12);                              // price · instalment · credit · deadline
            $t->string('label', 200);
            $t->decimal('amount', 18, 3)->nullable();
            $t->string('currency', 3)->nullable();
            $t->string('tax', 3)->nullable();                    // in · out، والفراغ: لا يقوله العقد
            $t->date('due_on')->nullable();
            $t->unsignedSmallInteger('days')->nullable();        // مهلةُ السداد من تاريخ الفاتورة
            // المقطعُ وموضعُه، ومحتوى الملفّ يومَ كُتب
            $t->text('quote');
            $t->char('quote_sum', 64);
            $t->uuid('attachment_id');
            $t->char('file_sum', 64)->nullable();
            $t->unsignedSmallInteger('page')->nullable();
            $t->boolean('is_matched')->default(false);           // وُجد المقطعُ حرفاً في نصّ الملفّ
            $t->string('state', 10)->default('waiting');         // waiting · verified · dropped · replaced · ended
            $t->uuid('replaces_id')->nullable();
            $t->uuid('written_by')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->uuid('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('closed_reason', 300)->nullable();
            $t->timestamps();
            $t->index(['contract_id', 'state'], 'contract_terms_contract_idx');
            $t->index('attachment_id', 'contract_terms_file_idx');
        });
        if (! Schema::hasTable('contract_invoices')) Schema::create('contract_invoices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('contract_id');
            $t->uuid('term_id')->nullable();
            $t->uuid('fin_document_id');
            // المستندُ نفسُه ما دام الربطُ قائماً، ثم فراغ: فاتورةٌ واحدةٌ في عقدٍ واحد
            $t->uuid('live_key')->nullable()->unique('contract_invoices_live');
            $t->uuid('linked_by')->nullable();
            $t->uuid('removed_by')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->timestamps();
            $t->index(['contract_id', 'removed_at'], 'contract_invoices_contract_idx');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
