<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_01_29_092000_a_government_exchange_is_a_thread_with_proof_at_its_edges.php
 *
 * المراسلةُ وحدةُ سجلٍّ (`letters`): كتابٌ من جهةٍ أو إليها، بيوم وصوله أو إرساله وما يثبته، وموعدِ الردِّ كما ذكره، وما يردُّ عليه.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legal_letters')) Schema::create('legal_letters', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('title', 300);
            $t->uuid('company_id')->nullable();
            $t->string('direction', 20)->nullable();
            $t->string('kind', 40)->nullable();
            $t->string('authority', 200)->nullable();
            $t->string('ref_no', 120)->nullable();
            $t->date('letter_on')->nullable();
            $t->date('handed_on')->nullable();
            $t->string('proof', 300)->nullable();
            $t->date('reply_by')->nullable()->index();
            $t->uuid('answers_id')->nullable()->index();
            $t->uuid('case_id')->nullable()->index();
            $t->uuid('document_id')->nullable()->index();
            $t->uuid('owner_id')->nullable()->index();
            $t->text('asks')->nullable();
            $t->string('status', 60)->nullable()->index();
            $t->text('notes')->nullable();
            $t->json('tags')->nullable();
            $t->json('custom')->nullable();
            $t->json('meta')->nullable();
            $t->integer('version')->default(1);
            $t->boolean('archived')->default(false);
            $t->uuid('created_by')->nullable()->index();
            $t->uuid('updated_by')->nullable();
            $t->index(['company_id', 'status'], 'legal_letters_company_idx');
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
