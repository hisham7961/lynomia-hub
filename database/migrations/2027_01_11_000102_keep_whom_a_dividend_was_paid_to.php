<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الدفعةُ تحفظ لمن دُفعت كما كُتب يومَها: كيانُه ورقمُ هويّته، لا اسمُه. وإن لم يُعرف صاحبُها قال شخصٌ لمن هي، بسببه.
 * والربطُ يحفظ هويّةَ الشركة يومَ اقتُرح: ما اختلف عنها ولا يُعرف من كتبه يُقال لمن يتحقّق.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legal_dividend_payments') && ! Schema::hasColumn('legal_dividend_payments', 'said_at')) Schema::table('legal_dividend_payments', function (Blueprint $t) {
            $t->uuid('paid_entity_id')->nullable();
            $t->text('paid_identifier')->nullable();              // معمّى بمفتاح التطبيق
            $t->uuid('said_holding_id')->nullable();              // ومع `said_at`: فراغُه «ليس من ملّاك ذلك اليوم»
            $t->uuid('said_by')->nullable();
            $t->timestamp('said_at')->nullable();
            $t->string('said_reason', 300)->nullable();
        });
        if (Schema::hasTable('legal_entity_companies') && ! Schema::hasColumn('legal_entity_companies', 'company_said')) Schema::table('legal_entity_companies', fn (Blueprint $t) => $t->json('company_said')->nullable());
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
