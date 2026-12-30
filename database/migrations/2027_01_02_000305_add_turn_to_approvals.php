<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **لمن الدورُ في طلبٍ بسلسلةٍ متتابعة؟** عمودٌ يُسأل في الاستعلام، والخطواتُ نفسُها في `meta.chain_*`.
 * فارغٌ في كلِّ ما سبق الهجرة وفي ما لا ترتيبَ له، فيُحسم كما كان.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('approvals', 'turn_id')) return;
        Schema::table('approvals', function (Blueprint $t) {
            $t->uuid('turn_id')->nullable();
            $t->index(['turn_id', 'status'], 'approvals_turn_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('approvals', 'turn_id')) return;
        Schema::table('approvals', fn (Blueprint $t) => $t->dropIndex('approvals_turn_idx'));
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn('turn_id'));
    }
};
