<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما يُحفظ وقتَ القرار: دليلُ البند مع النسخة، ودرجةُ الفرصة يومَ رُقّيت، وحالُ الفكرة قبل ربط مشروعها */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([['strategic_points', 'pinned', 'json'], ['opportunity_links', 'score', 'json'], ['strategic_initiative_projects', 'idea_was', 'string']] as [$table, $col, $type]) {
            if (Schema::hasColumn($table, $col)) continue;
            Schema::table($table, function (Blueprint $t) use ($col, $type) {
                $type === 'json' ? $t->json($col)->nullable() : $t->string($col, 60)->nullable();
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
