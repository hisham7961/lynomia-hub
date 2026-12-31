<?php

use App\Support\Assets\SiteHosts;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * موقعٌ واحدٌ لكلِّ نطاق، وما وجده النظرُ في حضورنا الرقمي بأوقاته.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_06_07_091000_what_was_found_on_our_sites_and_channels.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $t) {
            // نطاقُ الموقع مطبَّعاً. null = لم يُحسب بعد، وفارغٌ = ليس نطاقاً
            if (! Schema::hasColumn('websites', 'site_host')) $t->string('site_host', 191)->nullable()->index('websites_site_host_idx');
            // للسجل الأقدم من سجلات النطاق وحدَه: به لا يكتب نموذجان معاً موقعين لنطاقٍ واحد
            if (! Schema::hasColumn('websites', 'host_key')) $t->string('host_key', 191)->nullable()->unique('websites_host_key_unique');
        });
        SiteHosts::fill();   // المكرَّرُ القائم يبقى كما هو، ويُعرض ليدمجه إنسان

        if (! Schema::hasTable('presence_checks')) {
            Schema::create('presence_checks', function (Blueprint $t) {
                $t->id();                                    // تزايديّ: ترتيبُ ما وُجد
                $t->uuid('company_id');
                $t->string('module', 24);
                $t->uuid('record_id');
                $t->string('kind', 12);                      // down | cert
                $t->string('why', 12)->nullable();           // لماذا لم يُجب
                $t->timestamp('since')->nullable();          // متى بدأ
                $t->timestamp('seen_at')->nullable();        // آخرُ مرةٍ وُجد فيها
                $t->timestamp('over_at')->nullable();
                $t->string('ended', 12)->nullable();         // fixed | unwatched | off
                $t->json('facts')->nullable();
                $t->string('open_key', 100)->nullable()->unique('presence_checks_open_unique');   // واحدٌ مفتوحٌ لكلِّ سجلٍّ وصنف
                $t->timestamps();
                $t->index(['module', 'record_id', 'kind', 'id'], 'presence_checks_record_idx');
                $t->index(['company_id', 'over_at'], 'presence_checks_company_idx');
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
