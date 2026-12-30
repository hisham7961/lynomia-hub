<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما بُنيت عليه المسودة: بصمةُ قراءاتها (فلا تُكتب أخرى لحالٍ لم تتغيّر)، ويومُ آخر رقمٍ فيها */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasColumn('ai_runs', 'read_digest')) Schema::table('ai_runs', fn (Blueprint $t) => $t->char('read_digest', 64)->nullable());
        if (! Schema::hasColumn('ai_runs', 'figures_until')) Schema::table('ai_runs', fn (Blueprint $t) => $t->date('figures_until')->nullable());
    }

    public function down(): void
    {
        foreach (['figures_until', 'read_digest'] as $c) if (Schema::hasColumn('ai_runs', $c)) Schema::table('ai_runs', fn (Blueprint $t) => $t->dropColumn($c));
    }
};
