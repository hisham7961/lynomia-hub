<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما قاله التوقعُ يومَ قيل، وما كان حين مضت أيامُه */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('planning_said')) Schema::create('planning_said', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('what', 40);                   // أساسُ الرقم، أو cash
            $t->string('span', 4);                    // 1m | 3m | 4w | 13w
            $t->char('said_month', 7);                // قولٌ واحدٌ في كلِّ شهر: أوّلُه
            $t->date('said_on');
            $t->date('due_on');
            $t->char('currency', 3);
            $t->string('expected', 40);               // نصوصٌ عشرية
            $t->string('low', 40)->nullable();
            $t->string('high', 40)->nullable();
            $t->string('state', 10)->default('waiting');   // waiting | checked | unknown
            $t->string('actual', 40)->nullable();
            $t->string('off_percent', 20)->nullable();
            $t->boolean('was_within')->nullable();
            $t->date('checked_on')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'what', 'span', 'said_month'], 'ps_one_a_month_uq');
            $t->index(['company_id', 'state', 'due_on'], 'ps_due_idx');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
