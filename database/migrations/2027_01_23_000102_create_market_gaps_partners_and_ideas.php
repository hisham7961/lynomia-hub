<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** فجواتُ سوقٍ ندرسه، ومن قد نعمل معه فيه، وبلادٌ اقتُرحت ولم تناسبنا. لكلٍّ مصدرُه ويومُه */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('market_gaps')) Schema::create('market_gaps', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->uuid('market_id');
            $t->string('found_key', 60)->nullable();      // ما وجده Hub: من أين. وفراغُه: كتبه إنسان
            $t->string('kind', 20);
            $t->string('said', 1000);
            $t->string('offer', 500)->nullable();         // ما الذي نستطيعه
            $t->string('source', 200);
            $t->string('url', 500)->nullable();
            $t->date('seen_on');
            $t->string('state', 10);                      // kept | refused | over
            $t->string('why', 500)->nullable();
            $t->uuid('made_by');
            $t->uuid('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->timestamps();
            $t->unique(['market_id', 'found_key'], 'mg_market_found_uq');
        });
        if (! Schema::hasTable('market_partners')) Schema::create('market_partners', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->uuid('market_id');
            $t->string('name', 160);
            $t->string('role', 20);
            $t->string('source', 200);
            $t->string('url', 500)->nullable();
            $t->date('seen_on');
            $t->string('note', 1000)->nullable();
            $t->json('checks');                           // كلُّ فحصٍ بحاله وورقته وآخرِ يومٍ لها
            $t->string('state', 10)->default('found');    // found | agreed | dropped
            $t->string('why', 500)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->uuid('made_by');
            $t->uuid('changed_by')->nullable();
            $t->timestamps();
            $t->index(['market_id', 'state'], 'mpa_market_state_idx');
        });
        if (! Schema::hasTable('market_ideas')) Schema::create('market_ideas', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->char('country', 2);
            $t->json('kinds');                            // الأسبابُ التي رُدّت: سببٌ من نوعٍ آخر يُعيد السؤال
            $t->string('why', 500);
            $t->uuid('made_by');
            $t->timestamps();
            $t->unique(['company_id', 'country'], 'mi_company_country_uq');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
