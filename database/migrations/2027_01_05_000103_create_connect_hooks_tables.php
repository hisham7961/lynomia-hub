<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **رسائلُ المزوّدين:** تطرق بابَ Hub القائم (`/hook/{token}`)، ويُعاد طلبُ ما تعنيه من المصدر.
 *
 * - `connect_hooks`: عنوانُ رسائل مصدرٍ واحد. الاسمُ في العنوان يُعرض مرّةً ولا تبقى إلا بصمتُه، وسرُّه مختوم.
 * - `connect_hook_refusals`: ما رُدّ عند الباب، عدداً لكلِّ يومٍ وسبب. ولا يبقى شيءٌ ممّا جاء.
 * - `connect_deliveries`: رسالةٌ دخلت وما صار من أمرها. ومتنُها مختومٌ ما دام يلزم، ولا يُحفظ حيث يكفي رقمُها.
 *
 * `live_source` = المصدرُ ما دام العنوانُ قائماً وnull بعد إغلاقه: لا عنوانين لمصدر، على المحرّكين.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_09_090000
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('connect_hooks')) Schema::create('connect_hooks', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connect_source_id')->index();
            $t->uuid('live_source')->nullable()->unique('connect_hooks_one_of_a_source');
            $t->char('door', 64)->unique('connect_hooks_door');
            $t->string('ends_with', 4);                     // آخرُ أحرف العنوان، ليُعرف به
            $t->text('sealed')->nullable();
            $t->text('sealed_before')->nullable();          // السرُّ الذي قبله، ما دامت رسائلُه في الطريق
            $t->dateTime('before_until')->nullable();
            $t->dateTime('secret_at')->nullable();
            $t->string('state', 8);                         // waits|open|paused|closed
            $t->dateTime('opened_at')->nullable();
            $t->unsignedInteger('lock_version')->default(1);
            $t->uuid('made_by');
            $t->dateTime('closed_at')->nullable();
            $t->uuid('closed_by')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'state']);
        });

        if (! Schema::hasTable('connect_hook_refusals')) Schema::create('connect_hook_refusals', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id')->index();
            $t->unsignedBigInteger('connect_hook_id');
            $t->date('on_day');                             // بتوقيت UTC
            $t->string('why', 24);
            $t->unsignedBigInteger('times')->default(1);
            $t->integer('off_by')->nullable();              // بكم ثانيةٍ يبعد الوقتُ الذي ذكرته آخرُها، وما قبلنا سالب
            $t->dateTime('first_at')->nullable();
            $t->dateTime('last_at')->nullable();
            $t->unique(['connect_hook_id', 'on_day', 'why'], 'connect_hook_refusals_once');
        });

        if (! Schema::hasTable('connect_deliveries')) Schema::create('connect_deliveries', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->unsignedBigInteger('connect_hook_id');
            $t->uuid('connect_source_id');
            $t->char('once', 64);                           // بصمةُ رقمها عند المزوّد: الرقمُ نفسُه رسالةٌ واحدة
            $t->char('digest', 64);                         // بصمةُ كلامها
            $t->string('kind', 120);
            $t->mediumText('sealed')->nullable();
            $t->unsignedInteger('bytes');
            $t->unsignedInteger('times')->default(1);
            $t->dateTime('said_at')->nullable();
            $t->dateTime('received_at')->nullable();
            $t->string('state', 12)->default('waiting');    // waiting|working|done|not_for_us|held_back|set_aside|dropped
            $t->string('why', 64)->nullable();
            $t->string('detail', 64)->nullable();
            $t->unsignedSmallInteger('tries')->default(0);
            $t->dateTime('due_at')->nullable();
            $t->uuid('lease')->nullable()->index();
            $t->dateTime('lease_until')->nullable();
            $t->string('dataset', 40)->nullable();
            $this->exact($t->string('key', 191)->nullable());
            $t->json('came')->nullable();                   // ما صار من أمرها، أعداداً
            $t->dateTime('worked_at')->nullable();
            $t->uuid('again_by')->nullable();
            $t->dateTime('again_at')->nullable();
            $t->string('again_why', 300)->nullable();
            $t->unique(['connect_hook_id', 'once'], 'connect_deliveries_once');
            $t->index(['connect_hook_id', 'digest', 'received_at'], 'connect_deliveries_same_words');
            $t->index(['connect_hook_id', 'received_at'], 'connect_deliveries_last');
            $t->index(['company_id', 'state', 'due_at'], 'connect_deliveries_due');
            $t->index(['connect_source_id', 'dataset', 'key'], 'connect_deliveries_same_row');
        });
    }

    public function down(): void
    {
        foreach (['connect_deliveries', 'connect_hook_refusals', 'connect_hooks'] as $table) Schema::dropIfExists($table);
    }

    /** رقمُ المزوّد يفرّق بين الحرف الكبير والصغير */
    private function exact(ColumnDefinition $column): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $column->collation('utf8mb4_bin');
    }
};
