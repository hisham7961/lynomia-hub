<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * نصوصُ PDF المحفوظةُ قُرئت بقارئٍ يعيد السطرَ العربيَّ مقلوباً. تُنزع بصمتُها لا نصُّها، فتُقرأ من جديدٍ
 * في جولاتِ `hub:project-sources` التالية على دفعات.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attachment_texts')) DB::table('attachment_texts')->where('kind', 'pdf')->update(['checksum' => null]);
    }

    public function down(): void
    {
        // لا شيءَ يُعاد: البصمةُ تُكتب مع القراءةِ التالية
    }
};
