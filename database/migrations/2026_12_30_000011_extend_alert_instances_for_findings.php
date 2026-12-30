<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أعمدةُ تنبيهات المحرّكات (`AlertEngine::raise`): نصٌّ ورابطٌ داخليّ، ورقمُ الوقوع، ومن أُبلغ به.
 * ورابطٌ على الإشعار نفسِه لما لا سجلَّ وراءه (تنبيهُ شركةٍ أو فترة).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('alert_instances')) {
            Schema::table('alert_instances', function (Blueprint $t) {
                if (! Schema::hasColumn('alert_instances', 'body')) $t->text('body')->nullable();
                if (! Schema::hasColumn('alert_instances', 'link')) $t->string('link', 500)->nullable();
                if (! Schema::hasColumn('alert_instances', 'episode')) $t->unsignedInteger('episode')->default(0);
                if (! Schema::hasColumn('alert_instances', 'notified_to')) $t->json('notified_to')->nullable();
                // مفاتيحُ حقول الوحدة التي تظهر قيمُها في النصّ — من حُجبت عنه لا يقرؤها هنا
                if (! Schema::hasColumn('alert_instances', 'shown_fields')) $t->string('shown_fields', 300)->nullable();
            });
        }
        if (Schema::hasTable('notifications_hub')) {
            Schema::table('notifications_hub', function (Blueprint $t) {
                if (! Schema::hasColumn('notifications_hub', 'link')) $t->string('link', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['alert_instances' => ['body', 'link', 'episode', 'notified_to', 'shown_fields'], 'notifications_hub' => ['link']] as $table => $cols) {
            if (! Schema::hasTable($table)) continue;
            $live = array_values(array_filter($cols, fn ($c) => Schema::hasColumn($table, $c)));
            if ($live) Schema::table($table, fn (Blueprint $t) => $t->dropColumn($live));
        }
    }
};
