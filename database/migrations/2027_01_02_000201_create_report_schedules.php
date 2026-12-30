<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** التقاريرُ المجدولة ومستلموها وما أُرسل منها. التقريرُ المحفوظُ نفسُه صفٌّ في `saved_views` (module='report') */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('report_schedules')) {
            Schema::create('report_schedules', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('saved_view_id')->unique();
                $t->uuid('owner_id')->index();
                $t->string('frequency', 10);                 // daily · weekly · monthly
                $t->unsignedTinyInteger('day')->nullable();  // يومُ الأسبوع (١ الاثنين … ٧ الأحد) أو الشهر (١–٢٨)
                $t->unsignedTinyInteger('hour');
                $t->boolean('active')->default(true);
                $t->timestamp('since')->nullable();          // لا يُستحقُّ دورٌ قبله
                $t->string('last_slot', 10)->nullable();     // الدورُ الذي أُنجز كلُّه
                $t->string('last_status', 20)->nullable();
                $t->timestamp('last_run_at')->nullable();
                $t->unsignedTinyInteger('failures')->default(0);
                $t->timestamps();
                $t->index(['active', 'id']);
            });
        }
        if (! Schema::hasTable('report_schedule_people')) {
            Schema::create('report_schedule_people', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('schedule_id');
                $t->uuid('user_id')->index();
                $t->timestamps();
                $t->unique(['schedule_id', 'user_id'], 'report_people_once');
            });
        }
        if (! Schema::hasTable('report_deliveries')) {
            Schema::create('report_deliveries', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('schedule_id');
                $t->uuid('user_id')->index();
                $t->string('slot', 10);
                $t->string('status', 20);                    // sent · incomplete · no_access · failed
                $t->timestamps();
                // القفلُ الذي يجعل تشغيلَ المجدول مرّتين إرسالاً واحداً
                $t->unique(['schedule_id', 'slot', 'user_id'], 'report_delivery_once');
            });
        }
    }

    public function down(): void
    {
        foreach (['report_deliveries', 'report_schedule_people', 'report_schedules'] as $t) Schema::dropIfExists($t);
    }
};
