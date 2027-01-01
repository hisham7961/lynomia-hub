<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** يومُ انتهاء العمل بالمقالة والسياسة. فارغٌ = لا نهايةَ معلومة */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['kb_articles', 'policies'] as $t) {
            if (Schema::hasTable($t) && ! Schema::hasColumn($t, 'ends_on')) Schema::table($t, fn (Blueprint $b) => $b->date('ends_on')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['policies', 'kb_articles'] as $t) {
            if (Schema::hasColumn($t, 'ends_on')) Schema::table($t, fn (Blueprint $b) => $b->dropColumn('ends_on'));
        }
    }
};
