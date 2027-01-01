<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** متابعةُ صفحات النصوص الرسمية (E-074): ما قُرئ آخرَ مرّة، وما تغيّر فيه. لا تُقرأ صفحةٌ حتى يطلب إنسانٌ متابعتَها. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('law_source_watches')) Schema::create('law_source_watches', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('source_id')->unique('law_source_watches_source');
            $t->string('state', 8);                              // on · off
            $t->uuid('set_by')->nullable();                      // آخرُ من شغّلها أو أوقفها
            $t->string('url', 700);                              // العنوانُ الذي قُرئ منه النصُّ المحفوظ
            $t->longText('text')->nullable();                    // آخرُ ما قُرئ، سطراً سطراً. فارغ: لم تُقرأ بعد
            $t->longText('skips')->nullable();                   // أسطرٌ علّمها إنسانٌ أنها تتغيّر كلَّ مرّة: [{id, shape, line, by, on}]
            $t->longText('doubt')->nullable();                   // ما قُرئ ولم يُعرف أهو النصّ، ينتظر من ينظر
            $t->string('landed', 700)->nullable();               // الصفحةُ التي حُوِّلنا إليها، وفيها `doubt`
            $t->string('landed_ok', 700)->nullable();            // تحويلٌ قال إنسانٌ إنه إلى النصّ
            $t->dateTime('read_at')->nullable();                 // آخرُ قراءةٍ نجحت
            $t->string('last', 16)->nullable();                  // جوابُ آخر محاولة (`SourceWatch::states`)
            $t->unsignedSmallInteger('misses')->default(0);
            $t->dateTime('tried_at')->nullable();
            $t->dateTime('next_at')->nullable();
            $t->dateTime('busy_until')->nullable();
            $t->index(['state', 'next_at'], 'law_source_watches_due');
            $t->timestamps();
        });

        if (! Schema::hasTable('law_source_changes')) Schema::create('law_source_changes', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('source_id');
            $t->uuid('pack_id');
            $t->string('kind', 8);                               // text · gone · back
            $t->dateTime('since')->nullable();                   // آخرُ قراءةٍ قبله
            $t->dateTime('seen_at');
            $t->longText('added')->nullable();                   // [[رقمُ السطر، السطر]…]
            $t->longText('removed')->nullable();
            $t->unsignedInteger('added_count')->default(0);
            $t->unsignedInteger('removed_count')->default(0);
            $t->text('rules')->nullable();                       // نسخُ القواعد المعتمدة التي صارت تحتاج نظراً
            $t->dateTime('done_at')->nullable();
            $t->uuid('done_by')->nullable();
            $t->string('done_note', 500)->nullable();
            $t->index(['source_id', 'done_at'], 'law_source_changes_open');
            $t->index(['pack_id', 'seen_at'], 'law_source_changes_pack');
            $t->timestamps();
        });

        if (! Schema::hasTable('law_source_moves')) Schema::create('law_source_moves', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('source_id');
            $t->longText('was');                                 // سطرٌ مُعلَّمٌ كما كان
            $t->longText('now');
            $t->dateTime('seen_at');
            $t->text('rules')->nullable();                       // نسخُ القواعد التي قد يمسّها
            $t->index(['source_id', 'seen_at'], 'law_source_moves_of');
            $t->timestamps();
        });

        if (! Schema::hasTable('law_source_texts')) Schema::create('law_source_texts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('source_id');
            $t->string('digest', 64);
            $t->longText('text');                                // كما كان ساعةَ التوقيع
            $t->unique(['source_id', 'digest'], 'law_source_texts_one');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
