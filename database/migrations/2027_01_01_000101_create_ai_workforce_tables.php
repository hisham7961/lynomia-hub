<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الموظفون الرقميون: من هم وبأيّ شروط، ومن أوقفهم، وجولاتُ عملهم وخطواتُها.
 * المهمّةُ نفسُها تبقى في `tasks`، والكلفةُ في `ai_usage_events`، والاقتراحُ في `ai_proposals` — لا دفترَ موازياً.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce (أُعيدت كتابتُه)
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_deployments')) Schema::create('ai_deployments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 80);
            $t->string('role_key', 40);
            $t->uuid('company_id')->index();
            $t->string('state', 12)->default('draft');            // draft | active | retired
            $t->uuid('version_id')->nullable();                   // النسخةُ السارية
            $t->uuid('responsible_user_id')->nullable()->index(); // مسؤولُ النسخة السارية، وقبلها مسؤولُ أوّل مسودة
            $t->uuid('created_by')->nullable();
            $t->timestamps();
        });

        if (! Schema::hasTable('ai_deployment_versions')) Schema::create('ai_deployment_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('deployment_id');
            $t->unsignedInteger('number');
            $t->string('state', 12)->default('draft');            // draft | approved | rejected
            $t->uuid('responsible_user_id');
            $t->json('skills');
            $t->unsignedTinyInteger('level')->default(1);         // ١ إلى ٣
            $t->string('cadence', 12)->nullable();                // daily | weekly — للمستوى الثالث وحدَه
            $t->unsignedBigInteger('run_cap_micro');
            $t->unsignedBigInteger('month_cap_micro');
            $t->text('instructions')->nullable();
            $t->char('digest', 64)->nullable();                   // بصمةُ الشروط ساعةَ اعتمادها
            $t->uuid('created_by')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 300)->nullable();
            $t->timestamps();
            $t->unique(['deployment_id', 'number']);
        });

        if (! Schema::hasTable('ai_holds')) Schema::create('ai_holds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('scope', 12);                              // everything | company | deployment
            $t->uuid('company_id')->nullable()->index();
            $t->uuid('deployment_id')->nullable()->index();
            $t->string('why', 300);
            $t->uuid('placed_by')->nullable();
            $t->timestamp('placed_at')->nullable();
            $t->uuid('lifted_by')->nullable();
            $t->timestamp('lifted_at')->nullable()->index();
            $t->string('lifted_why', 300)->nullable();
            $t->timestamps();
        });

        if (! Schema::hasTable('ai_runs')) Schema::create('ai_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('task_id');
            $t->uuid('deployment_id');
            $t->uuid('version_id')->nullable();                   // آخرُ نسخةٍ عمل بها
            $t->uuid('company_id')->index();
            $t->unsignedInteger('number');                        // جولةُ المهمّة: الإعادةُ جولةٌ جديدة
            $t->string('came_from', 8)->default('person');        // person | self
            $t->uuid('asked_by')->nullable();
            $t->string('period_key', 20)->nullable();
            $t->string('state', 12)->default('queued');
            $t->string('why', 300)->nullable();                   // لماذا توقّف
            $t->string('note', 1000)->nullable();                 // سببُ الإعادة كما كتبه من أعادها
            $t->uuid('lease')->nullable();
            $t->timestamp('lease_until')->nullable();
            $t->timestamp('not_before')->nullable();
            $t->unsignedInteger('rests')->default(0);
            $t->longText('result')->nullable();                   // المسودة (مشفَّرة)
            $t->json('result_sources')->nullable();               // مصادرُها بلا قيم — لإعادة فحص من يقرؤها
            $t->string('caveat', 300)->nullable();                // ما يجب أن يعرفه قارئُ المسودة عن نقصها
            $t->timestamp('finished_at')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 1000)->nullable();
            $t->timestamps();
            $t->unique(['task_id', 'number']);
            $t->unique(['deployment_id', 'period_key']);          // دورةٌ واحدةٌ لكلِّ يومٍ أو أسبوع
            $t->index(['state', 'not_before', 'created_at']);
        });

        if (! Schema::hasTable('ai_run_steps')) Schema::create('ai_run_steps', function (Blueprint $t) {
            $t->uuid('id')->primary();                            // وهو `request_id` ندائِها في دفتر الاستهلاك
            $t->uuid('run_id');
            $t->unsignedInteger('position');
            $t->string('kind', 10);                               // read | think | propose
            $t->string('act', 40);
            $t->string('skill', 40)->nullable();
            $t->text('args')->nullable();
            $t->string('state', 10)->default('running');          // running | done | refused | failed | unclear
            $t->string('why', 300)->nullable();
            $t->longText('result')->nullable();                   // ما قُرئ أو قيل (مشفَّر) — يُمحى حين تنتهي الجولة
            $t->uuid('version_id')->nullable();
            $t->timestamp('started_at')->nullable();
            $t->timestamp('done_at')->nullable();
            $t->timestamps();
            $t->unique(['run_id', 'position']);
        });

        if (Schema::hasTable('tasks') && ! Schema::hasColumn('tasks', 'assignee_deployment_id')) {
            Schema::table('tasks', fn (Blueprint $t) => $t->uuid('assignee_deployment_id')->nullable()->index('tasks_digital_idx'));
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tasks', 'assignee_deployment_id')) {
            Schema::table('tasks', function (Blueprint $t) {
                $t->dropIndex('tasks_digital_idx');
                $t->dropColumn('assignee_deployment_id');
            });
        }
        foreach (['ai_run_steps', 'ai_runs', 'ai_holds', 'ai_deployment_versions', 'ai_deployments'] as $t) Schema::dropIfExists($t);
    }
};
