<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * (C-006) `call_id`: معرّفُ النداء عند البوّابة، وبه تُطابَق كلفةٌ وصلت بعد التسوية. فارغٌ لما لم يُعرَف لها به (ما قبل هذه الهجرة، وفحصُ الاعتماد).
 * و`billed_at`: متى وصلت، فلا تُحسب مرّتين.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_usage_events', function (Blueprint $t) {
            if (! Schema::hasColumn('ai_usage_events', 'call_id')) $t->string('call_id', 120)->nullable();
            if (! Schema::hasColumn('ai_usage_events', 'billed_at')) $t->timestamp('billed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ai_usage_events', fn (Blueprint $t) => $t->dropColumn(['call_id', 'billed_at']));
    }
};
