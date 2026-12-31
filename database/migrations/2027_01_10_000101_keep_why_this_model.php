<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (C-009) `route`: النماذجُ التي سبقت هذا في سلسلته ولم تُنادَ أو أخفقت، وسببُ كلٍّ منها. فارغٌ حين كان الأوّلَ. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage_events', function (Blueprint $t) {
            if (! Schema::hasColumn('ai_usage_events', 'route')) $t->json('route')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_events', fn (Blueprint $t) => $t->dropColumn('route'));
    }
};
