<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * (C-050) قواعدُ القراءة من خارج Hub: مفتاحُ إيقافٍ واحد، وما قرّره المالكُ في كلِّ موقع، وكم قُرئ اليوم، وسقفُ كلِّ شركة.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Research/{Rules,Limits} (`research_pauses`، `research_hosts`، `research_usage`)
 */
return new class extends Migration
{
    public function up(): void
    {
        // الإيقافُ قائمٌ ما دام `lifted_at` فارغاً، ويبقى صفُّه بعد رفعه
        if (! Schema::hasTable('outside_stops')) Schema::create('outside_stops', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('why', 300);
            $t->uuid('placed_by')->nullable();
            $t->timestamp('placed_at')->nullable();
            $t->uuid('lifted_by')->nullable();
            $t->timestamp('lifted_at')->nullable()->index('outside_stops_open');
            $t->timestamps();
        });
        if (! Schema::hasTable('outside_hosts')) Schema::create('outside_hosts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('host', 190)->unique('outside_hosts_host');
            $t->string('standing', 10)->default('open');   // open = كما هو · closed = لا يُقرأ · allowed = أذن به المالكُ بالاسم
            $t->string('why', 300)->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->unsignedInteger('gap_seconds')->nullable();       // كتبه المالك
            $t->unsignedInteger('robots_seconds')->nullable();    // طلبه الموقعُ في robots.txt
            $t->timestamp('next_at')->nullable();
            $t->unsignedSmallInteger('failures')->default(0);
            $t->timestamp('rests_until')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
        });
        // عدّادُ اليوم: `all`، و`c:<شركة>`، و`h:<موقع>`
        if (! Schema::hasTable('outside_counts')) Schema::create('outside_counts', function (Blueprint $t) {
            $t->id();
            $t->date('day');
            $t->string('scope', 200);
            $t->unsignedInteger('used')->default(0);
            $t->unique(['day', 'scope'], 'outside_counts_day_scope');
        });
        if (! Schema::hasTable('outside_company_limits')) Schema::create('outside_company_limits', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id')->unique('outside_company_limits_one');
            $t->unsignedInteger('a_day');
            $t->uuid('written_by')->nullable();
            $t->timestamps();
        });
        if (! Schema::hasColumn('outside_visits', 'company_id')) Schema::table('outside_visits', fn (Blueprint $t) => $t->uuid('company_id')->nullable());
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
