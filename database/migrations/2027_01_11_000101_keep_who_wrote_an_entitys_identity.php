<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** من كتب هويّةَ الكيان بعد بدئه (`meta.prepared_by`): فلا يتحقّق وحدَه من أنها تطابق شركتَه */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legal_entities') || Schema::hasColumn('legal_entities', 'meta')) return;
        Schema::table('legal_entities', fn (Blueprint $t) => $t->json('meta')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('legal_entities', 'meta')) Schema::table('legal_entities', fn (Blueprint $t) => $t->dropColumn('meta'));
    }
};
