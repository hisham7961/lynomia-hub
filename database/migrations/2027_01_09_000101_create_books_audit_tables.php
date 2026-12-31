<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تدقيقُ الدفاتر: ما فُحص ومتى (`books_checks`، يُعاد حسابُه كلَّه)، وما وُجد وقرارُ الإنسان فيه (`books_findings`).
 *
 * الملاحظةُ تُعرف ببصمة شرطها: الفحصُ والشرطُ والمصدرُ والسجلّ. و`state` ما كان عليه السجلُّ حين حُكم عليه: القرارُ في مبلغٍ
 * لا يسري على مبلغٍ غيرِه. واسمُ الطرف لا يُحفظ، بل رقمُه: يُقرأ من المرآة لمن له أن يراه.
 *
 * الأصل: premier-dash `bcbd06372` جدولا `audit_runs` و`audit_findings`، بلا ما يخصّ PostgreSQL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('books_checks')) {
            Schema::create('books_checks', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('company_id');
                $t->string('check_key', 40);
                $t->date('from_day');                              // أوّلُ السنة، أو 1970-01-01 لما يُسأل عن حاله الآن
                $t->date('to_day');
                $t->string('status', 16);                          // clean|found|not_checked
                $t->string('code', 32)->nullable();
                $t->string('said', 400)->nullable();               // لماذا لم يُفحص
                $t->unsignedBigInteger('examined')->default(0);
                $t->unsignedInteger('affected')->default(0);       // كلُّ ما وُجد، ولو لم تُحفظ صفوفُه كلُّها
                $t->json('notes')->nullable();                     // ما قابله ولم يحكم فيه
                $t->dateTime('checked_at')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->unique(['company_id', 'check_key', 'from_day'], 'books_check_unique');
            });
        }
        if (! Schema::hasTable('books_findings')) {
            Schema::create('books_findings', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('company_id');
                $t->uuid('odoo_company_id');                       // المصدرُ، ومنه الاتصال
                $t->string('check_key', 40);
                $t->string('found_as', 40);                        // الشرطُ الذي وُجد
                $t->char('fingerprint', 64);
                $t->date('from_day');                              // السنةُ التي وُجد فيها
                $t->string('kind', 16);                            // entry|document|payment|account|month|series|company
                $t->string('record', 190);
                $t->string('reference', 190);
                $t->date('day')->nullable();
                $t->decimal('amount', 20, 6)->nullable();
                $t->string('currency_code', 3)->nullable();
                $t->unsignedBigInteger('partner_odoo_id')->nullable();
                $t->json('facts')->nullable();
                $t->json('open')->nullable();                      // ما يفتحه من سطور الدفتر
                $t->char('state', 40);
                $t->dateTime('first_seen_at');
                $t->dateTime('last_seen_at');
                $t->dateTime('gone_at')->nullable();
                $t->dateTime('back_at')->nullable();
                $t->string('decision', 12)->nullable();            // fine|accepted|task
                $t->char('decided_state', 40)->nullable();
                $t->string('reason', 500)->nullable();
                $t->uuid('decided_by')->nullable();
                $t->dateTime('decided_at')->nullable();
                $t->uuid('task_id')->nullable();
                $t->timestamp('created_at')->nullable();
                $t->timestamp('updated_at')->nullable();
                $t->unique(['company_id', 'fingerprint'], 'books_finding_unique');
                $t->index(['company_id', 'gone_at', 'check_key'], 'books_finding_open');
                $t->index(['company_id', 'check_key', 'from_day'], 'books_finding_stretch');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('books_findings');
        Schema::dropIfExists('books_checks');
    }
};
