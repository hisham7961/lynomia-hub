<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما يُقدَّم لجهةٍ عن فترة: فوق سجلِّ الامتثال. موعدُه موعدُ السجلّ، وإيصالُه من أدلّته */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('compliance_filings')) return;
        Schema::create('compliance_filings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('item_id');
            $t->uuid('company_id');
            $t->uuid('legal_entity_id');
            $t->date('period_from');
            $t->date('period_to');
            $t->unsignedInteger('no')->default(1);               // الأوّلُ، ثم ما يصحّحه أو ما فُتح بعد أن تُرك
            $t->uuid('amends_id')->nullable();
            $t->string('open_key', 80)->nullable()->unique('compliance_filings_open');   // السجلُّ وشركتُه ما دام مفتوحاً: واحدٌ لكلِّ سجلٍّ في شركته
            $t->string('state', 12)->default('draft');           // draft · waiting · approved · filed · dropped
            $t->string('basis', 12);                             // rule · person
            $t->uuid('rule_version_id')->nullable();
            $t->string('said_by', 200)->nullable();
            $t->string('said_where', 300)->nullable();
            $t->text('summary')->nullable();
            $t->boolean('said_private')->default(false);         // كتبه من يرى الخاصَّ من ملفّ الكيان: لا يُقرأ إلا لمن يراه
            $t->string('title_was', 300)->nullable();            // عنوانُ السجلّ وجهتُه كما اعتُمدا: السجلُّ قد يتغيّر بعدها أو يُنقل
            $t->string('authority_was', 200)->nullable();
            $t->uuid('paper_id')->nullable();                    // مرفقٌ على سجلِّ الامتثال
            $t->string('paper_print', 64)->nullable();
            $t->json('hands')->nullable();                       // كلُّ من كتب فيه: لا يعتمده
            $t->uuid('created_by')->nullable();
            $t->uuid('prepared_by')->nullable();
            $t->timestamp('prepared_at')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('digest', 64)->nullable();                // بصمةُ ما اعتُمد
            $t->string('returned_why', 500)->nullable();
            $t->date('filed_on')->nullable();
            $t->uuid('filed_by')->nullable();
            $t->timestamp('recorded_at')->nullable();
            $t->string('reference', 120)->nullable();
            $t->uuid('receipt_id')->nullable();                  // دليلٌ في evidence_links
            $t->string('shared_why', 500)->nullable();           // لماذا يكفي إيصالٌ واحدٌ لالتزامين، بقول من سجّله
            $t->date('due_was')->nullable();                     // موعدُ السجلّ يومَ سُجّل التقديم، قبل أن ينتقل
            $t->string('result', 12)->nullable();                // accepted · rejected
            $t->date('result_on')->nullable();
            $t->string('result_note', 500)->nullable();
            $t->uuid('result_by')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 500)->nullable();
            $t->timestamps();
            $t->unique(['item_id', 'company_id', 'period_from', 'period_to', 'no'], 'compliance_filings_period');
            $t->index(['company_id', 'state'], 'compliance_filings_company');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
