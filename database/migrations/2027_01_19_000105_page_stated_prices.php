<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (C-051) ما أعلنته الصفحةُ بياناً يُعرض بجانب سطورها، ومتى لم يعد عنوانٌ يُقرأ فلا يُكتب منه سعر */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('page_versions') && ! Schema::hasColumn('page_versions', 'stated')) Schema::table('page_versions', function (Blueprint $t) {
            $t->json('stated')->nullable();
            $t->timestamp('left_at')->nullable();
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('page_versions', 'stated')) Schema::table('page_versions', fn (Blueprint $t) => $t->dropColumn(['stated', 'left_at']));
    }
};
