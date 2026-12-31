<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_02_05_140000_a_privileged_document_is_absent_without_its_own_key.php
 *
 * السريةُ المهنية على الوثيقة وعلى المرفق: من وسمها ومتى ولماذا، ولأيِّ قضية. وبصمةُ الملفِّ نفسِه، فلا يخرج برابط مشاركةٍ وهو هو.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['documents', 'attachments'] as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'privileged_at')) continue;
            Schema::table($table, function (Blueprint $t) use ($table) {
                $t->timestamp('privileged_at')->nullable()->index($table . '_privileged_idx');
                $t->uuid('privileged_by')->nullable();
                $t->string('privilege_reason', 500)->nullable();
                $t->uuid('privileged_for_case_id')->nullable();
                // بصمةُ ملفِّ الوثيقة وقتَ وسمها. وللمرفق بصمتُه من يوم رفعه (`checksum`)
                if ($table === 'documents') $t->string('privileged_sum', 64)->nullable();
            });
        }

        if (Schema::hasTable('share_links') && ! Schema::hasColumn('share_links', 'checksum')) {
            Schema::table('share_links', fn (Blueprint $t) => $t->string('checksum', 64)->nullable());
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
