<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما قاله فاحصُ الملفات فيما ليس مرفقاً: ملفُّ حقلٍ أو تعليقٍ أو غرفة بيانات. المرفقُ يحمل حالتَه في صفّه */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('file_scans')) return;
        Schema::create('file_scans', function (Blueprint $t) {
            $t->id();
            $t->char('path_hash', 64)->unique();   // المسارُ أطولُ من أن يُفهرس على MySQL
            $t->string('path', 500);
            $t->string('state', 20);               // clean | infected | too_large
            $t->string('engine', 60)->nullable();
            $t->string('version', 120)->nullable();
            $t->string('finding', 160)->nullable();
            $t->timestamp('scanned_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('file_scans');
    }
};
