<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * مفتاحُ السقف فريدٌ داخل نطاقه لا في النظام كلّه: «المفتاح مستعمل» كانت تقول لمن لا يرى سقفَ شركةٍ أخرى إنه موجود.
 * يُرخى قيدٌ ولا يُمسّ صفّ: ما كان فريداً في النظام فريدٌ في نطاقه.
 */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_budgets')) return;
        if (! Schema::hasIndex('ai_budgets', 'ai_budgets_scope_key_uq')) Schema::table('ai_budgets', fn (Blueprint $t) => $t->unique(['scope_type', 'scope_id', 'key'], 'ai_budgets_scope_key_uq'));
        if (Schema::hasIndex('ai_budgets', 'ai_budgets_key_unique')) Schema::table('ai_budgets', fn (Blueprint $t) => $t->dropUnique('ai_budgets_key_unique'));
    }

    public function down(): void
    {
        // مفتاحٌ استُعمل في نطاقين لا يقبله القيدُ القديم: يبقى الجديدُ ولا يُحذف سقف
        if (DB::table('ai_budgets')->groupBy('key')->havingRaw('COUNT(*) > 1')->select('key')->exists()) return;
        if (! Schema::hasIndex('ai_budgets', 'ai_budgets_key_unique')) Schema::table('ai_budgets', fn (Blueprint $t) => $t->unique('key', 'ai_budgets_key_unique'));
        if (Schema::hasIndex('ai_budgets', 'ai_budgets_scope_key_uq')) Schema::table('ai_budgets', fn (Blueprint $t) => $t->dropUnique('ai_budgets_scope_key_uq'));
    }
};
