<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * تحسينٌ على فكرةٍ أو تغييرٍ أو مهمةٍ قائمة، بخطِّ أساسٍ يقرؤه النظام قبل التنفيذ، وما قيل عن قيمته: متوقَّعاً، ثم
 * مقيساً، ثم مصدَّقاً ممّن لم ينفّذه. القيمةُ لا تُعدَّل: ما يتغيّر نسخةٌ بعدها.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_21_*.php (`enterprise_improvements` و`enterprise_values`)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('improvements')) {
            Schema::create('improvements', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('company_id');
                $t->string('name', 160);
                $t->string('module', 20);                    // ideas | changes | tasks
                $t->uuid('record_id');
                $t->string('gauge', 80);                     // figure:… | kpi:… | result:…
                $t->string('gauge_name', 200);
                $t->char('gauge_print', 64);                 // معادلتُه يومَ كُتب خطُّ الأساس: إن تغيّرت لا يُقارن بها
                $t->string('unit', 40)->nullable();
                $t->string('better', 4);                     // up | down
                $t->unsignedSmallInteger('days');            // نافذةُ القياس
                $t->decimal('base', 24, 6);                  // خطُّ الأساس: قرأه النظام ولم يُكتب بيد
                $t->date('base_from')->nullable();           // لما يُجمع على أيام
                $t->date('base_to');
                $t->uuid('created_by');
                $t->string('state', 8)->default('open');     // open | dropped
                $t->string('dropped_why', 300)->nullable();
                $t->uuid('dropped_by')->nullable();
                $t->date('dropped_on')->nullable();
                $t->timestamps();
                $t->index(['company_id', 'state'], 'im_company_state_idx');
                $t->index(['module', 'record_id'], 'im_record_idx');
            });
        }
        if (! Schema::hasTable('improvement_values')) {
            Schema::create('improvement_values', function (Blueprint $t) {
                $t->id();                                    // تزايديّ: ما كُتب آخراً يُعرف من رقمه
                $t->uuid('improvement_id');
                $t->uuid('company_id');
                $t->string('kind', 8);                       // expected | measured | attested
                $t->unsignedInteger('version');
                $t->decimal('amount', 24, 6);                // بوحدة مقياسه: موجبٌ لما تحسّن، سالبٌ لما ساء
                $t->decimal('cost', 20, 3)->nullable();      // null = لا نعرفها، وليس صفراً
                $t->char('cost_currency', 3)->nullable();
                $t->json('ground')->nullable();              // قبلُ وبعدُ بأيامهما
                $t->text('beside')->nullable();              // ما حدث غيرُه في تلك الأيام
                $t->string('note', 600)->nullable();
                $t->uuid('written_by')->nullable();          // null = قرأه النظام
                $t->decimal('moved_to', 24, 6)->nullable();  // ما يقوله المصدرُ اليوم إن خالف ما كُتب
                $t->timestamp('moved_at')->nullable();
                $t->timestamp('ended_at')->nullable();       // حلّت محلَّها نسخةٌ بعدها
                $t->timestamps();
                $t->unique(['improvement_id', 'kind', 'version'], 'iv_improvement_kind_version_uq');
                $t->index(['company_id', 'kind', 'ended_at'], 'iv_company_kind_idx');
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
