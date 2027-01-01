<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** من أين جاءت المسودةُ التي اقترحها الذكاء: المصدرُ ويومُ قراءته والنموذج. فارغةٌ لما كتبه إنسان */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('law_rule_versions') && ! Schema::hasColumn('law_rule_versions', 'drafted')) {
            Schema::table('law_rule_versions', fn (Blueprint $t) => $t->json('drafted')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('law_rule_versions', 'drafted')) Schema::table('law_rule_versions', fn (Blueprint $t) => $t->dropColumn('drafted'));
    }
};
