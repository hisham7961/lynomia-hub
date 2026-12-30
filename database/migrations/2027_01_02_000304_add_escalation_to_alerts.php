<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * التصعيدُ مرّةً في النوبة: `unanswered_since` يُختم على تنبيهٍ يُرفع والتصعيدُ إلى الأعلى مفعَّل (فما كان مفتوحاً
 * قبل التفعيل أو قبل هذه الهجرة لا يصعد)، ثم متى صُعّد وإلى من. و`notifications_hub.escalated` إشعارٌ في
 * نوبةٍ صُعّدت: به تعرف القاعدةُ الحقليّةُ أنها صعّدت من قبل.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_instances', function (Blueprint $t) {
            if (! Schema::hasColumn('alert_instances', 'unanswered_since')) $t->dateTime('unanswered_since')->nullable();
            if (! Schema::hasColumn('alert_instances', 'escalated_at')) $t->dateTime('escalated_at')->nullable();
            if (! Schema::hasColumn('alert_instances', 'escalated_to')) $t->json('escalated_to')->nullable();
        });
        if (! Schema::hasColumn('notifications_hub', 'escalated')) {
            Schema::table('notifications_hub', fn (Blueprint $t) => $t->boolean('escalated')->default(false));
        }
        // نوبةٌ صُعّدت قبل الهجرة لا تصعد مرّةً أخرى بعدها
        DB::table('notifications_hub')->where('kind', 'like', 'rule:%')->where('text', 'like', '🔺 مُتصاعد (%')->update(['escalated' => true]);
    }

    public function down(): void
    {
        Schema::table('alert_instances', fn (Blueprint $t) => $t->dropColumn(['unanswered_since', 'escalated_at', 'escalated_to']));
        Schema::table('notifications_hub', fn (Blueprint $t) => $t->dropColumn('escalated'));
    }
};
