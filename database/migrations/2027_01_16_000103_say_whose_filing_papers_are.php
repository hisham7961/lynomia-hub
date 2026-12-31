<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** أوراقُ التقديمات وإيصالاتُها: لأيِّ شركةٍ وكيان، وأفيها بيانٌ خاصّ. تبقى لها ولو نُقل السجلُّ الذي هي عليه أو حُذف */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('compliance_filing_papers')) return;
        Schema::create('compliance_filing_papers', function (Blueprint $t) {
            $t->uuid('id')->primary();   // معرّفُ المرفق نفسُه
            $t->uuid('filing_id')->index('compliance_filing_papers_filing');
            $t->uuid('item_id');
            $t->uuid('company_id')->index('compliance_filing_papers_company');
            $t->uuid('legal_entity_id');
            $t->boolean('private')->default(true);
            $t->timestamps();
        });
        // ما كُتب قبلها: ورقةُ كلِّ تقديمٍ وإيصالُه، ومثلُ كلامه
        if (! Schema::hasTable('compliance_filings')) return;
        foreach (DB::table('compliance_filings')->orderBy('id')->get() as $f) {
            $receipt = $f->receipt_id === null || ! Schema::hasTable('evidence_links') ? null : DB::table('evidence_links')->where('id', $f->receipt_id)->value('source_id');
            foreach (array_filter([$f->paper_id, $receipt]) as $id) DB::table('compliance_filing_papers')->insertOrIgnore(['id' => $id, 'filing_id' => $f->id, 'item_id' => $f->item_id, 'company_id' => $f->company_id,
                'legal_entity_id' => $f->legal_entity_id, 'private' => $f->said_private, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
