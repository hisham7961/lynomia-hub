<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * صفحاتٌ كتبها إنسانٌ لنراقبها. يُحفظ منها بصمةُ كلِّ سطرٍ لا نصُّ الصفحة، ومن كلِّ تغيُّرٍ أسطرٌ قليلة مما جدّ.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_06_06_091000_what_is_watched_and_what_changed_on_it.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('watched_pages')) {
            Schema::create('watched_pages', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('company_id');
                $t->uuid('competitor_id')->nullable();       // صفحةُ منافسٍ مسجل، أو فارغٌ لصفحةٍ عامة
                $t->string('name', 160);
                $t->string('url', 700);
                $t->char('url_key', 64);
                $t->string('words', 160)->nullable();        // ما يهمّ منها، وإلا فكلُّها
                $t->string('every', 8)->default('day');      // day | week
                $t->string('state', 8)->default('on');       // on | off
                $t->uuid('created_by');
                // آخرُ نظرة: حالُها ومتى كانت، ومتى قُرئت فعلاً
                $t->string('last', 12)->nullable();
                $t->timestamp('tried_at')->nullable();
                $t->timestamp('read_at')->nullable();
                $t->timestamp('next_at')->nullable();
                $t->unsignedSmallInteger('misses')->default(0);
                $t->unsignedSmallInteger('in_a_row')->default(0);   // كم نظرةً متتاليةً تغيّرت فيها
                $t->string('title', 200)->nullable();
                $t->string('landed', 700)->nullable();       // إلى أين حوّلت
                $t->mediumText('prints')->nullable();        // بصماتُ السطور متتابعةً، ١٢ خانةً لكلٍّ
                $t->json('kept')->nullable();                // السطورُ التي فيها ما يهمّ، إن حُدّد
                $t->date('looks_on')->nullable();
                $t->unsignedSmallInteger('looks')->default(0);
                $t->timestamp('busy_until')->nullable();     // تُقرأ الآن: لا ينظر إليها اثنان معاً
                $t->timestamps();
                $t->unique(['company_id', 'url_key'], 'wp_company_url_unique');
                $t->index(['state', 'next_at'], 'wp_due_idx');
            });
        }
        if (! Schema::hasTable('watched_page_changes')) {
            Schema::create('watched_page_changes', function (Blueprint $t) {
                $t->id();                                    // تزايديّ: ترتيبُ الأخبار
                $t->uuid('page_id');
                $t->uuid('company_id');
                $t->string('kind', 8);                       // text | gone | back
                $t->timestamp('seen_at')->nullable();
                $t->timestamp('since')->nullable();          // متى قُرئت آخرَ مرةٍ قبله
                $t->json('added')->nullable();
                $t->unsignedInteger('added_count')->default(0);
                $t->json('was')->nullable();                 // ما كان في السطور التي تهمّ
                $t->unsignedInteger('gone_count')->default(0);
                $t->uuid('done_by')->nullable();
                $t->timestamp('done_at')->nullable();
                $t->timestamps();
                $t->index(['page_id', 'id'], 'wpc_page_idx');
                $t->index(['company_id', 'done_at'], 'wpc_company_idx');
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
