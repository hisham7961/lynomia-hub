<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-010) اعتمادُ مقالٍ من قاعدة المعرفة للموظفين الرقميين في شركةٍ أو مكتبٍ منها، وإلى متى. النصُّ يبقى في `kb_articles` وحدَه */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_knowledge')) Schema::create('ai_knowledge', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->uuid('office_id')->nullable();
            $t->uuid('article_id');
            $t->char('digest', 64);
            $t->uuid('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->date('expires_on');
            $t->uuid('withdrawn_by')->nullable();
            $t->timestamp('withdrawn_at')->nullable();
            $t->string('withdrawn_why', 300)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'withdrawn_at', 'expires_on'], 'ai_knowledge_force_idx');
            $t->index('article_id', 'ai_knowledge_article_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_knowledge');
    }
};
