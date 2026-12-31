<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * سوقٌ ننظر في دخوله، وما نعرفه عنه بيومه ومصدره، وورقةُ دخوله بنسخها. ليس هذا جدولَ `territories`: تلك مناطقُ
 * عمل المندوبين، وهذا سوقٌ قد لا نكون فيه بعد.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_06_09_09{0,1}000_*.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('markets')) {
            Schema::create('markets', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('company_id');
                $t->string('name', 120);
                $t->string('country', 60)->nullable();
                $t->string('about', 500)->nullable();        // ما يدخل فيه وما لا يدخل
                $t->string('buyers', 10)->default('both');   // people | firms | both
                $t->string('state', 10)->default('open');    // open | aside
                $t->string('state_why', 300)->nullable();
                $t->uuid('state_by')->nullable();
                $t->date('state_on')->nullable();
                $t->char('same_key', 40)->unique();          // الشركةُ والاسم والبلد: لا سوقَ مرتين
                $t->uuid('created_by')->nullable();
                $t->timestamps();
                $t->index(['company_id', 'state'], 'mk_company_state_idx');
            });
        }
        if (! Schema::hasTable('market_facts')) {
            Schema::create('market_facts', function (Blueprint $t) {
                $t->id();                                    // تزايديّ: ما كُتب آخراً يُعرف من رقمه
                $t->uuid('market_id');
                $t->uuid('company_id');
                $t->string('question', 20);
                $t->string('kind', 10);                      // source | told | assumed
                $t->text('body')->nullable();
                $t->decimal('value', 24, 6)->nullable();
                $t->decimal('value_to', 24, 6)->nullable();
                $t->char('currency', 3)->nullable();
                $t->string('counts', 200)->nullable();       // ماذا يعدّ هذا الرقم
                $t->unsignedSmallInteger('about_year')->nullable();
                $t->string('source', 200);                   // المصدر، أو من قاله، أو على أيِّ أساسٍ يُفترض
                $t->string('url', 500)->nullable();
                $t->date('seen_on');
                $t->uuid('written_by');
                $t->timestamp('withdrawn_at')->nullable();
                $t->uuid('withdrawn_by')->nullable();
                $t->string('withdrawn_why', 300)->nullable();
                $t->timestamps();
                $t->index(['market_id', 'question', 'seen_on'], 'mf_market_question_idx');
            });
        }
        if (! Schema::hasTable('market_papers')) {
            Schema::create('market_papers', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('market_id');
                $t->uuid('company_id');
                $t->unsignedInteger('version');
                $t->text('offer');                           // بماذا ندخل
                $t->json('asks');                            // ما يُحسم قبل الدخول: حُسم أو لم يُحسم أو لا يلزم
                $t->text('stops')->nullable();               // متى نتوقف
                $t->text('note')->nullable();
                $t->json('stood');                           // ما كنا نعرفه وما نفترضه وما لا نعرفه يومَ كُتبت
                $t->char('print', 64);
                $t->uuid('written_by');
                $t->string('verdict', 10)->nullable();       // go | wait | no
                $t->uuid('decided_by')->nullable();
                $t->timestamp('decided_at')->nullable();
                $t->uuid('decision_id')->nullable();         // القرارُ نفسُه في سجل القرارات
                $t->timestamps();
                $t->unique(['market_id', 'version'], 'mp_market_version_uq');
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
