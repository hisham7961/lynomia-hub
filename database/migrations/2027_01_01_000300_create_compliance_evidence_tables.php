<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الالتزامُ بدليله، والخطرُ بتعرّضه، والتقويمُ والنسخُ المعتمدة والتمارين. إضافيّةٌ فقط: السجلّاتُ القائمة
 * (`compliance` و`obligations` و`issues` و`policies`) تبقى هي السجلّ، ولا صفَّ قديماً يتغيّر.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['compliance_items', 'contract_obligations'] as $table) {
            Schema::table($table, function (Blueprint $t) use ($table) {
                if (! Schema::hasColumn($table, 'every_months')) $t->unsignedSmallInteger('every_months')->nullable();   // كلَّ كم شهر، وnull = مرّةٌ واحدة
                if (! Schema::hasColumn($table, 'source')) $t->text('source')->nullable();                                // من أين جاء، كما كتبه المستخدم
            });
        }

        Schema::table('issues', function (Blueprint $t) {
            if (! Schema::hasColumn('issues', 'exposure')) $t->decimal('exposure', 18, 3)->nullable();                    // null = غيرُ معروف، لا صفر
            if (! Schema::hasColumn('issues', 'exposure_cur')) $t->string('exposure_cur', 20)->nullable();
            if (! Schema::hasColumn('issues', 'exposure_basis')) $t->string('exposure_basis', 40)->nullable();
            if (! Schema::hasColumn('issues', 'controls')) $t->text('controls')->nullable();
            if (! Schema::hasColumn('issues', 'review_on')) $t->date('review_on')->nullable();
        });

        if (! Schema::hasTable('work_calendars')) {
            Schema::create('work_calendars', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('scope', 120)->unique();                     // company:<id> · country:<كما كُتبت في الشركة>
                $t->json('weekend')->nullable();                        // أيّامُ ISO (1 الإثنين … 7 الأحد)، وnull = لم تُكتب
                $t->string('move_rule', 12)->nullable();                // none · next · previous
                $t->uuid('set_by')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('work_days_off')) {
            Schema::create('work_days_off', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('calendar_id');
                $t->date('day');
                $t->string('name', 160);
                $t->uuid('added_by')->nullable();
                $t->timestamps();
                $t->unique(['calendar_id', 'day'], 'work_days_off_once');
            });
        }

        if (! Schema::hasTable('work_years')) {
            Schema::create('work_years', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('calendar_id');
                $t->unsignedSmallInteger('year');
                $t->string('source', 300);                              // المرجعُ الذي نُقلت منه القائمة
                $t->uuid('declared_by')->nullable();
                $t->timestamps();
                $t->unique(['calendar_id', 'year'], 'work_years_once');
            });
        }

        if (! Schema::hasTable('written_versions')) {
            Schema::create('written_versions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->string('module', 40);
                $t->uuid('record_id');
                $t->uuid('company_id')->nullable()->index();
                $t->unsignedInteger('number');
                $t->string('state', 12)->default('draft');              // draft · waiting · in_force · replaced
                $t->longText('body');
                $t->string('changed', 500)->nullable();                 // ما الذي تغيّر
                $t->json('facts')->nullable();                          // خطّةُ التعافي: ما تغطّيه وأزمنتُها وما تعتمد عليه
                $t->json('writers')->nullable();
                $t->uuid('sent_by')->nullable();
                $t->timestamp('sent_at')->nullable();
                $t->string('returned_why', 500)->nullable();
                $t->uuid('approved_by')->nullable();
                $t->timestamp('approved_at')->nullable();
                $t->boolean('owner_exception')->default(false);         // اعتمد المالكُ ما كتبه
                $t->timestamps();
                $t->unique(['module', 'record_id', 'number'], 'written_versions_once');
                $t->index(['company_id', 'state'], 'written_versions_state_idx');
            });
        }

        if (! Schema::hasTable('continuity_exercises')) {
            Schema::create('continuity_exercises', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('policy_id');
                $t->uuid('company_id')->nullable()->index();
                $t->unsignedInteger('version_number');                  // النسخةُ التي كانت نافذةً يومَها
                $t->date('day');
                $t->string('kind', 12);                                 // tabletop · restore · full
                $t->string('outcome', 12);                              // passed · partly · failed
                $t->unsignedInteger('took_minutes')->nullable();        // null = لم يُقَس
                $t->text('found')->nullable();
                $t->uuid('recorded_by')->nullable();
                $t->timestamps();
                $t->index(['policy_id', 'day'], 'continuity_exercises_day_idx');
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
