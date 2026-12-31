<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (C-053) إحصاءٌ رسميٌّ كما نُشر: السنةُ والمصدرُ ويومُ قراءتنا. ورقمٌ عدّله ناشرُه صفٌّ جديد لا كتابةٌ فوق القديم */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('official_series')) Schema::create('official_series', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('country', 2);
            $t->string('series', 30);
            $t->string('state', 10)->default('wanted');   // wanted · read · empty (الناشرُ لا رقمَ عنده) · failed
            $t->string('why', 40)->nullable();
            $t->uuid('asked_by')->nullable();
            $t->timestamp('tried_at')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->date('published_on')->nullable();
            $t->timestamps();
            $t->unique(['country', 'series'], 'official_series_one');
        });
        if (! Schema::hasTable('official_numbers')) Schema::create('official_numbers', function (Blueprint $t) {
            $t->id();
            $t->string('country', 2);
            $t->string('series', 30);
            $t->unsignedSmallInteger('year');
            $t->decimal('number', 30, 6);
            $t->date('published_on')->nullable();
            $t->timestamp('first_read_at')->nullable();
            $t->timestamp('last_read_at')->nullable();
            $t->index(['country', 'series', 'year', 'id'], 'official_numbers_of');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
