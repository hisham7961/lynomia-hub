<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **بأيِّ قاعدةٍ حُسب هذا الرقم؟** معادلةُ المؤشّر تُعدَّل واسمُه باقٍ، فيصير رقمُ اليوم ورقمُ الأمس شيئين باسمٍ واحد.
 *
 * `rule_since` فارغٌ حتى أوّلِ تغيير: القاعدةُ الأولى ساريةٌ منذ بُني المؤشّر. وما تغيّر قبل هذه الهجرة يُستعاد من
 * سجلِّ التدقيق، وفيه القاعدةُ بالكلمات قبلَ كلِّ تعديلٍ وبعدَه.
 */
return new class extends Migration
{
    public function up(): void
    {
        $lacks = fn (string $col) => ! Schema::hasColumn('kpi_defs', $col);
        if ($lacks('rule_version')) Schema::table('kpi_defs', fn (Blueprint $t) => $t->unsignedInteger('rule_version')->default(1));
        if ($lacks('rule_since')) Schema::table('kpi_defs', fn (Blueprint $t) => $t->timestamp('rule_since')->nullable());
        if ($lacks('rules_before')) Schema::table('kpi_defs', fn (Blueprint $t) => $t->json('rules_before')->nullable());

        foreach (DB::table('kpi_defs')->where('rule_version', 1)->whereNull('rule_since')->pluck('id')->chunk(200) as $ids) $this->recall($ids->all());
    }

    /** @param list<string> $ids */
    private function recall(array $ids): void
    {
        $was = [];
        $words = fn ($json) => (string) ((array) json_decode((string) $json, true) + ['formula' => ''])['formula'];
        $edits = DB::table('audits')->whereIn('record_id', $ids)->whereIn('action', ['تعديل مؤشر KPI', 'إصلاح مؤشر KPI'])->orderBy('id');
        foreach ($edits->get(['record_id', 'user_id', 'before', 'after', 'created_at']) as $a) {
            if (($old = $words($a->before)) === '' || ($new = $words($a->after)) === '' || $old === $new) continue;
            $was[$a->record_id][] = ['v' => count($was[$a->record_id] ?? []) + 1, 'words' => $old, 'until' => (string) $a->created_at, 'by' => $a->user_id];
        }
        foreach ($was as $id => $rules) {
            DB::table('kpi_defs')->where('id', $id)->update(['rule_version' => count($rules) + 1, 'rule_since' => end($rules)['until'],
                'rules_before' => json_encode(array_slice($rules, -20), JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        foreach (['rules_before', 'rule_since', 'rule_version'] as $col) {
            if (Schema::hasColumn('kpi_defs', $col)) Schema::table('kpi_defs', fn (Blueprint $t) => $t->dropColumn($col));
        }
    }
};
