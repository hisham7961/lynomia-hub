<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * السجلُّ الذي تدور عنه المحادثة (`App\Support\Ai\Ask\AskSubject`): وحدتُه ومعرّفُه فقط، بلا عنوانٍ ولا قيمة.
 * والصلاحيّةُ تُفحص عند كلِّ سؤالٍ وكلِّ عرض، لا مرّةً عند الحفظ.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ask_threads') || Schema::hasColumn('ask_threads', 'about_module')) return;
        Schema::table('ask_threads', function (Blueprint $t) {
            $t->string('about_module', 40)->nullable();
            $t->string('about_id', 64)->nullable();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md)
    }
};
