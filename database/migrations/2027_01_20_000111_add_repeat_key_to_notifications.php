<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما يُقال لصاحبه مرّةً واحدة: القاعدةُ تمنع الثاني ولو جاء الاثنان معاً. وفارغٌ = إشعارٌ عاديّ */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notifications_hub', 'repeat_key')) Schema::table('notifications_hub', fn (Blueprint $t) => $t->string('repeat_key', 120)->nullable());
        if (! Schema::hasIndex('notifications_hub', 'notifications_hub_once')) Schema::table('notifications_hub', fn (Blueprint $t) => $t->unique(['user_id', 'repeat_key'], 'notifications_hub_once'));
    }

    public function down(): void
    {
        if (Schema::hasIndex('notifications_hub', 'notifications_hub_once')) Schema::table('notifications_hub', fn (Blueprint $t) => $t->dropUnique('notifications_hub_once'));
        if (Schema::hasColumn('notifications_hub', 'repeat_key')) Schema::table('notifications_hub', fn (Blueprint $t) => $t->dropColumn('repeat_key'));
    }
};
