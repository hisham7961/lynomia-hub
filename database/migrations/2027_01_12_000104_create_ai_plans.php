<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (C-060) طلبٌ واحدٌ يُقسم على موظفين رقميين. والعملُ نفسُه مهامُّ في `tasks`: هنا الطلبُ وخطواتُه ومن أسندها */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_plans')) Schema::create('ai_plans', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id')->index();
            $t->uuid('asked_by')->index();
            $t->text('request');
            $t->string('playbook', 40)->nullable();
            $t->unsignedSmallInteger('playbook_version')->nullable();
            $t->string('chosen_by', 10)->nullable();   // rules | model | person
            $t->timestamp('model_asked_at')->nullable();
            $t->string('state', 12)->default('proposed');   // proposed | given | dropped
            $t->timestamp('given_at')->nullable();
            $t->timestamps();
        });
        if (! Schema::hasTable('ai_plan_steps')) Schema::create('ai_plan_steps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('plan_id');
            $t->unsignedTinyInteger('position');
            $t->string('title', 160);
            $t->string('skill', 40);
            $t->json('args')->nullable();
            $t->uuid('deployment_id')->nullable();
            $t->uuid('task_id')->nullable()->unique();
            $t->string('why', 300)->nullable();   // لماذا لم يأخذها أحد
            $t->timestamps();
            $t->unique(['plan_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_plan_steps');
        Schema::dropIfExists('ai_plans');
    }
};
