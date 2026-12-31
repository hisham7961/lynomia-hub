<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** نصُّ الملفِّ المرفقِ بالمحادثة، مشفَّراً (`AskFile`): يُمحى مع صفِّها، ولا يُحفظ أصلُه */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ask_threads') && ! Schema::hasColumn('ask_threads', 'file')) {
            Schema::table('ask_threads', fn (Blueprint $t) => $t->mediumText('file')->nullable());
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md)
    }
};
