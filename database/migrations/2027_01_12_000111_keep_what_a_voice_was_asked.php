<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-019) سؤالُ القرار يُحفظ مع السؤال لا في وصف المهمّة: يقرأ المهمّةَ من لا يرى القرار */
return new class extends Migration {
    public function up(): void
    {
        if (Schema::hasTable('ai_voices') && ! Schema::hasColumn('ai_voices', 'question')) Schema::table('ai_voices', fn (Blueprint $t) => $t->text('question')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('ai_voices', 'question')) Schema::table('ai_voices', fn (Blueprint $t) => $t->dropColumn('question'));
    }
};
