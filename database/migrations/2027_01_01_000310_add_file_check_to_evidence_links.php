<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** هل ملفُّ الدليل على القرص، ومتى نُظر آخرَ مرّة. إضافيّةٌ فقط، وnull = لم يُنظر بعد */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('evidence_links', function (Blueprint $t) {
            if (! Schema::hasColumn('evidence_links', 'file_found')) $t->boolean('file_found')->nullable();
            if (! Schema::hasColumn('evidence_links', 'file_checked_on')) $t->date('file_checked_on')->nullable();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
