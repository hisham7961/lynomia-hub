<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما اختاره إنسانٌ ردّاً على سعر منافس، ومعه ما كان متوقَّعاً يومَها، وما رُئي بعده */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rival_answers')) Schema::create('rival_answers', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->uuid('item_id');
            $t->string('answer', 20);
            $t->string('why', 500);
            $t->date('look_on');                      // متى نعود إليه
            $t->string('state', 10)->default('chosen');   // chosen | done | looked | dropped
            $t->json('stood');                        // السعرُ والمتوقَّعُ يومَ اختير، نصوصاً عشرية
            $t->uuid('chosen_by');
            $t->date('done_on')->nullable();
            $t->uuid('done_by')->nullable();
            $t->string('outcome', 500)->nullable();   // ما رُئي بعده، أو لماذا تُرك
            $t->uuid('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->index(['item_id', 'state'], 'ra_item_state_idx');
            $t->index(['company_id', 'state', 'look_on'], 'ra_company_due_idx');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
