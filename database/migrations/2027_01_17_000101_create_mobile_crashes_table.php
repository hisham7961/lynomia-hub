<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** عطلٌ أغلق التطبيقَ على جهاز (`App\Support\Ops\AppCrash`): للجهاز لا لمن أرسله. عابرٌ بمقصِّ عيّنات الأخطاء */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mobile_crashes')) return;
        Schema::create('mobile_crashes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('installation_id')->nullable();
            $t->char('sent_key', 64)->unique();   // المرسَلُ مرّتين عطلٌ واحد
            $t->uuid('error_event_id')->nullable();
            $t->string('reason', 16);
            $t->dateTime('at')->nullable();
            $t->dateTime('at_from')->nullable();
            $t->dateTime('at_to')->nullable();
            $t->string('release', 20)->nullable();
            $t->string('os', 24)->nullable();
            $t->string('device_model', 40)->nullable();
            $t->string('signal', 16)->nullable();
            $t->string('exception_type', 120)->nullable();
            $t->string('exception_code', 24)->nullable();
            $t->unsignedInteger('hang_ms')->nullable();
            $t->boolean('foreground')->nullable();
            $t->unsignedBigInteger('rss_kb')->nullable();
            $t->json('frames')->nullable();
            $t->dateTime('created_at')->useCurrent();
            $t->index(['error_event_id', 'created_at'], 'mob_crash_event_idx');
            $t->index('created_at', 'mob_crash_age_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_crashes');
    }
};
