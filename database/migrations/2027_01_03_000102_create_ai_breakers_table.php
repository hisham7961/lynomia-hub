<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (C-010) حالُ الاتصال ببوّابة الذكاء، صفٌّ لكلِّ إعدادٍ لها ببصمته. حالٌ عابر: لا يدخل النسخة الاحتياطية */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ai_breakers')) return;
        Schema::create('ai_breakers', function (Blueprint $t) {
            $t->string('id', 64)->primary();
            $t->json('failed_at');                     // ثواني إخفاقات الاتصال التي ما زالت في النافذة
            $t->timestamp('opened_at')->nullable();
            $t->uuid('trial')->nullable();             // النداءُ الذي يجرّبها الآن
            $t->timestamp('trial_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_breakers');
    }
};
