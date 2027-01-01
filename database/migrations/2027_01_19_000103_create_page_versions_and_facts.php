<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * (C-051، E-028) من صفحةٍ مراقَبةٍ طلب إنسانٌ أن نستخرج منها: نسخُ نصِّها، وأسعارٌ قرأناها فيها بالسطر الذي قالها، وما اقتبسه إنسانٌ
 * منها جواباً. لا يدخل شيءٌ منها سجلَّ المنافسين ولا الأسواق حتى يقبله إنسان.
 *
 * الأصل: premier-dash bcbd06372 (`research_page_versions`، `research_observations`)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('watched_pages', 'facts')) Schema::table('watched_pages', function (Blueprint $t) {
            $t->boolean('facts')->default(false);
            $t->unsignedTinyInteger('within')->default(0);   // كم صفحةً أخرى من الموقع نفسِه تُقرأ معها
        });
        if (! Schema::hasTable('page_versions')) Schema::create('page_versions', function (Blueprint $t) {
            $t->id();
            $t->uuid('page_id');
            $t->uuid('company_id');
            $t->string('url', 700);
            $t->char('url_key', 64);
            $t->string('title', 200)->nullable();
            $t->char('print', 64);
            $t->mediumText('text');
            $t->boolean('cut')->default(false);      // الصفحةُ أطولُ مما نحفظ
            $t->unsignedInteger('unsure')->default(0);   // أسعارٌ لم نعرف لأيِّ شيءٍ هي
            $t->timestamp('first_read_at')->nullable();
            $t->timestamp('last_read_at')->nullable();
            $t->index(['page_id', 'url_key', 'id'], 'page_versions_of');
        });
        if (! Schema::hasTable('page_facts')) Schema::create('page_facts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('page_id');
            $t->uuid('company_id');
            $t->string('kind', 10);                  // price | answer
            $t->char('fact_key', 64);
            $t->string('name', 200)->nullable();
            $t->decimal('amount', 18, 3)->nullable();
            $t->string('currency', 3)->nullable();   // فارغةٌ = لم تقلها الصفحةُ بيقين
            $t->string('passage', 600);
            $t->string('url', 700);
            $t->char('url_key', 64);
            $t->timestamp('first_read_at')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->string('state', 10)->default('waiting');   // waiting | accepted | refused | gone
            $t->string('why', 300)->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('became', 60)->nullable();     // competitor_prices:5 أو market_facts:9
            $t->timestamps();
            $t->unique(['page_id', 'fact_key'], 'page_facts_once');
            $t->index(['company_id', 'state'], 'page_facts_waiting');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
