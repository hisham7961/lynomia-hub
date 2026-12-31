<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **الحسابُ عند المزوّد، وما فيه من مصادر** — الأساسُ المشترك للموصلات والملفات والحقائق.
 *
 * - الحسابُ عند شركةٍ واحدة. والمصدرُ (متجر، حساب بنك، حساب إعلان) يُسنده شخصٌ إلى شركة، وقبل الإسناد لا يُقرأ منه شيء.
 * - ما قُرئ يبقى لشركته: إسنادُ المصدر إلى أخرى يُنهي هذا الصفَّ ويفتح آخر، فلا تنتقل حقائقُ الأمس مع القرار.
 * - `live_key` = المفتاحُ ما دام الصفُّ قائماً، وnull بعد انتهائه: فهرسٌ فريدٌ يمنع مصدرين قائمين لشيءٍ واحد
 *   بلا فهارسَ جزئيّة (MySQL وSQLite يقبلان تكرارَ null).
 * - مفاتيحُ المزوّد حسّاسةٌ لحالة الأحرف: `utf8mb4_bin` على MySQL.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_01_081000
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('connect_accounts')) Schema::create('connect_accounts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');                         // الشركةُ التي تملك الحساب
            $t->string('provider', 64);                     // مفتاحُ البيان، أو `file` لما يدخل باليد
            $t->string('origin', 8)->default('shipped');    // shipped|written|file
            $t->unsignedInteger('manifest_version')->nullable();
            $t->string('name', 160);
            $t->json('settings')->nullable();               // ما كتبه شخص، ولا سرَّ فيه: للأسرار جدولُها
            $t->string('state', 16)->default('draft');
            $t->string('state_why', 64)->nullable();
            $t->dateTime('state_at')->nullable();
            $t->uuid('state_by')->nullable();
            $t->dateTime('asked_at')->nullable();
            $t->dateTime('answered_at')->nullable();
            $t->dateTime('failing_since')->nullable();      // مع `failing_why` معاً أو لا أحدَ منهما
            $t->string('failing_why', 64)->nullable();
            $t->unsignedInteger('lock_version')->default(1);
            $t->uuid('created_by')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'state']);
            $t->index(['provider', 'state']);
        });

        if (! Schema::hasTable('connect_sources')) Schema::create('connect_sources', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');                         // شركةُ حقائقه؛ وقبل الإسناد = `held_by`
            $t->uuid('connect_account_id');
            $t->uuid('held_by');                            // الشركةُ التي تملك الحساب
            $t->string('kind', 16);
            $this->exact($t->string('source_key', 191));
            $this->exact($t->string('live_key', 191)->nullable());
            $t->string('name', 160);
            $t->string('currency', 3)->nullable();
            $t->string('zone', 64)->default('UTC');
            $t->boolean('is_tax_inside')->nullable();       // null = لا نعرف، وليس «لا»
            $t->string('module', 40)->nullable();           // سجلُّ Hub الذي يمثّله: `banks`، `social`، `brands`…
            $t->uuid('record_id')->nullable();
            $t->string('state', 8)->default('found');       // found|given|ended
            $t->dateTime('seen_at')->nullable();
            $t->dateTime('given_at')->nullable();
            $t->uuid('given_by')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->string('ended_why', 64)->nullable();
            $t->timestamps();
            $t->unique(['connect_account_id', 'live_key'], 'connect_sources_once');
            $t->index(['company_id', 'state']);
            $t->index(['module', 'record_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_sources');
        Schema::dropIfExists('connect_accounts');
    }

    private function exact(\Illuminate\Database\Schema\ColumnDefinition $column): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $column->collation('utf8mb4_bin');
    }
};
