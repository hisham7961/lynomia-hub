<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * (C-008، E-007) لمن كان النداء: المكتبُ والموظفُ الرقميّ وأمرُ العمل (`tasks.id`) والجولة. فارغةٌ لما ليس من عمل موظفٍ رقميّ.
 * وما سبق هذه الهجرةَ يُنسب من جولته (`correlation`) إن بقيت.
 */
return new class extends Migration
{
    private const COLUMNS = ['office_id', 'deployment_id', 'order_id', 'run_id'];

    public function up(): void
    {
        foreach (self::COLUMNS as $c) {
            if (Schema::hasColumn('ai_usage_events', $c)) continue;
            Schema::table('ai_usage_events', function (Blueprint $t) use ($c) {
                $t->uuid($c)->nullable();
                $t->index([$c, 'created_at'], 'ai_usage_' . $c . '_idx');
            });
        }
        if (! Schema::hasTable('ai_runs')) return;
        DB::statement('UPDATE ai_usage_events SET run_id = correlation,
            order_id = (SELECT task_id FROM ai_runs WHERE ai_runs.id = ai_usage_events.correlation),
            deployment_id = (SELECT deployment_id FROM ai_runs WHERE ai_runs.id = ai_usage_events.correlation)
            WHERE run_id IS NULL AND feature = ? AND EXISTS (SELECT 1 FROM ai_runs WHERE ai_runs.id = ai_usage_events.correlation)', ['workforce']);
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $c) {
            if (! Schema::hasColumn('ai_usage_events', $c)) continue;
            Schema::table('ai_usage_events', function (Blueprint $t) use ($c) {
                $t->dropIndex('ai_usage_' . $c . '_idx');
                $t->dropColumn($c);
            });
        }
    }
};
