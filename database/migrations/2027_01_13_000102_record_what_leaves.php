<?php

use App\Support\Platform\Outward\Outward;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * قرارُ الإنسان قبل كلِّ إرسالٍ خارجي (E-066). وما كان يعمل قبله يُقيَّد كما هو: «يعمل من قبل، ولا يُعرف من شغّله»،
 * فلا يتوقّف رابطٌ ولا مسارٌ يوم الترقية.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('outward_decisions')) Schema::create('outward_decisions', function (Blueprint $t) {
            $t->id();                                            // ترتيبُها ترتيبُ وقوعها
            $t->string('act', 32);                               // mail · tg · link · api، أو جدولُ ما يعمل وحدَه
            $t->string('basis', 16);                             // person · standing · self · server · before
            $t->string('what', 190);
            $t->uuid('actor_id')->nullable();
            $t->string('subject_type', 40)->nullable();
            $t->string('subject_id', 40)->nullable();
            $t->string('destination', 190)->nullable();          // مُخفاةُ الوسط
            $t->string('digest', 64)->nullable();                // بصمةُ الوجهة والمحتوى ساعةَ القرار
            $t->string('request_id', 64)->nullable();
            $t->dateTime('decided_at');
            $t->index(['subject_type', 'subject_id', 'id'], 'outward_decisions_of');
        });
        foreach (['outbox', 'webhook_deliveries'] as $table) {
            if (! Schema::hasColumn($table, 'outward_id')) Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('outward_id')->nullable());
        }
        SchemaCache::flush();
        Outward::adopt();
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
