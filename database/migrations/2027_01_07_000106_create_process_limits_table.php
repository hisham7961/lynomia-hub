<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * كم اتُّفق أن يبقى العملُ في مرحلةٍ من مراحل عملية. وما عداها يُحسب من سجلِّ التدقيق ولا يُحفظ.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_2*.php (`enterprise_processes.agreed`)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('process_limits')) return;
        Schema::create('process_limits', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('module', 20);                    // tickets | requests | purchases | approvals | tasks
            $t->string('stage', 60);                     // حالةُ السجل كما في سجل الوحدات
            $t->unsignedInteger('version');
            $t->unsignedSmallInteger('days');
            $t->uuid('set_by');
            $t->timestamp('ended_at')->nullable();       // حلّت محلَّها نسخةٌ بعدها، أو أُلغيت
            $t->uuid('ended_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'module', 'stage', 'version'], 'pl_place_version_uq');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
