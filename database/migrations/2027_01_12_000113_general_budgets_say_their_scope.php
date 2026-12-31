<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * السقفُ العامّ كان معرّفُ نطاقه فارغاً، والفارغُ لا يساوي الفارغَ في قيدٍ فريد: ضغطتان معاً تكتبان المفتاحَ مرّتين.
 * صار يقول «الكل»، فيمنع القيدُ نفسُه المكرّر. وما تكرّر من قبلُ يبقى كما هو ولا يُحذف.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_budgets')) return;
        $said = DB::table('ai_budgets')->where('scope_type', 'global')->where('scope_id', 'all')->pluck('key')->flip()->all();
        foreach (DB::table('ai_budgets')->where('scope_type', 'global')->whereNull('scope_id')->orderBy('created_at')->orderBy('id')->get(['id', 'key']) as $b) {
            if (isset($said[$b->key])) continue;
            $said[$b->key] = true;
            DB::table('ai_budgets')->where('id', $b->id)->update(['scope_id' => 'all']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_budgets')) DB::table('ai_budgets')->where('scope_type', 'global')->where('scope_id', 'all')->update(['scope_id' => null]);
    }
};
