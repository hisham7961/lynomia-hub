<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ما يؤجَّل إلى نهاية الهدوء يبقى في الصندوق الصادر نفسِه: متى يُفرَج عنه، وأيُّ إشعارٍ وراءه (يُسأل عند
 * الإفراج هل بقي سببُه)، وهل هو حرجٌ فلا يؤجَّل. والإشعارُ يعرف التنبيهَ الذي ولّده.
 * إضافةٌ فارغة: ما كان في الصندوق قبلها يُرسل كما كان.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox', function (Blueprint $t) {
            if (! Schema::hasColumn('outbox', 'notification_id')) $t->uuid('notification_id')->nullable();
            if (! Schema::hasColumn('outbox', 'urgent')) $t->boolean('urgent')->default(false);
            if (! Schema::hasColumn('outbox', 'held_until')) $t->dateTime('held_until')->nullable();
        });
        if (! Schema::hasColumn('notifications_hub', 'alert_id')) {
            Schema::table('notifications_hub', fn (Blueprint $t) => $t->unsignedBigInteger('alert_id')->nullable()->index('notifications_alert_idx'));
        }
    }

    public function down(): void
    {
        Schema::table('outbox', fn (Blueprint $t) => $t->dropColumn(['notification_id', 'urgent', 'held_until']));
        Schema::table('notifications_hub', function (Blueprint $t) {
            $t->dropIndex('notifications_alert_idx');
            $t->dropColumn('alert_id');
        });
    }
};
