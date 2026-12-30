<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قياسُ النماذج (C-054): جولةٌ بميزانيّتها، وسؤالٌ لكلِّ نموذجٍ بنتيجتِه. نصُّ الجوابِ لا يُحفظ، والكلفةُ في `ai_usage_events`.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Benchmark (أُعيدت كتابتُه)
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_benchmark_runs')) Schema::create('ai_benchmark_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();                            // وهو `correlation` نداءاتِها في دفتر الاستهلاك
            $t->uuid('started_by')->nullable();
            $t->string('questions_version', 16);
            $t->unsignedBigInteger('budget_micro');
            $t->unsignedBigInteger('spent_micro')->nullable();    // عند نهايتها: صفوفُ الدفتر تُمحى بعد مدّتها
            $t->string('state', 10);                              // running | budget | stopped | done
            $t->unsignedTinyInteger('open_slot')->nullable()->unique();   // 1 ما دامت مفتوحة: جولةٌ واحدةٌ في كلِّ وقت
            $t->string('why', 300)->nullable();
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
        });

        if (! Schema::hasTable('ai_benchmark_cases')) Schema::create('ai_benchmark_cases', function (Blueprint $t) {
            $t->uuid('id')->primary();                            // وهو `request_id` نداءاتِه
            $t->uuid('run_id');
            $t->uuid('model_id');
            $t->char('model_print', 16);                          // ما كان وراء هذا النموذج ساعةَ القياس
            $t->string('question', 40);
            $t->unsignedInteger('position');                      // السؤالُ على النماذجِ كلِّها قبل الذي بعده
            $t->string('state', 10)->default('waiting');          // waiting | asked | failed
            $t->json('verdict')->nullable();
            $t->boolean('passed')->nullable();
            $t->string('failure', 40)->nullable();
            $t->unsignedBigInteger('cost_micro')->nullable();
            $t->unsignedInteger('ms')->nullable();
            $t->unsignedTinyInteger('tries')->default(0);
            $t->timestamp('asked_at')->nullable();
            $t->timestamps();
            $t->unique(['run_id', 'model_id', 'question']);
            $t->index(['run_id', 'state', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_benchmark_cases');
        Schema::dropIfExists('ai_benchmark_runs');
    }
};
