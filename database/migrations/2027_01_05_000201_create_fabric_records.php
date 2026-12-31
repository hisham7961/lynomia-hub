<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **ما قاله المصدر، بكلِّ حالةٍ مرّ بها** — أساسُ مخزن الحقائق.
 *
 * - `fabric_records`: حالةٌ واحدةٌ لشيءٍ واحد، تُكتب مرّةً ولا تُعدَّل. الحالةُ القائمةُ وحدَها تحمل `live_key`، وفهرسُه
 *   الفريدُ يمنع حالتين قائمتين بلا فهرسٍ جزئيّ.
 * - `fabric_turns`: دورُ الكتابة. صفٌّ لكلِّ مصدرٍ ونوع، يُقفل قبل أيِّ قراءة، و`n` يزيد مع كلِّ صفحة.
 * - `fabric_person_keys`: المفتاحُ الذي تصنع به الشركةُ بصماتِ الأشخاص. مختوم، ولا يخرج.
 * - `fabric_keep_rules`: كم يبقى النوعُ عند الشركة. كلُّ قرارٍ صفٌّ جديد.
 *
 * الأوقاتُ نصُّ UTC بطولٍ ثابت (`Y-m-d H:i:s.u`). والمفاتيحُ حسّاسةٌ لحالة الأحرف.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_02_090000
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fabric_records')) Schema::create('fabric_records', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connect_source_id');
            $t->string('dataset', 32);
            $this->exact($t->string('key', 191));
            $t->unsignedInteger('revision');
            $t->dateTime('seen_at', 6);                     // لحظةُ المصدر، وإلا لحظةُ القراءة (`is_ours`)
            $t->dateTime('taken_at', 6);
            $t->char('digest', 64);                         // بصمةُ الجسم بترتيبٍ ثابت: ترتيبُ مفاتيح JSON لا يُعتمد عليه
            $t->json('body');
            $t->boolean('is_gone')->default(false);
            $t->boolean('is_ours')->default(false);
            $this->exact($t->string('live_key', 191)->nullable());
            $t->string('person', 72)->nullable();
            $t->string('read_by', 80);                      // القارئُ ونسختُه
            $t->unsignedInteger('version');
            $t->uuid('run')->nullable();
            $t->string('mode', 12);
            $t->unique(['connect_source_id', 'dataset', 'key', 'revision'], 'fabric_records_state_once');
            $t->unique(['connect_source_id', 'dataset', 'live_key'], 'fabric_records_holds_once');
            $t->index(['company_id', 'dataset', 'taken_at']);
            $t->index(['company_id', 'person']);
            $t->index('run');
        });

        if (! Schema::hasTable('fabric_turns')) Schema::create('fabric_turns', function (Blueprint $t) {
            $t->uuid('connect_source_id');
            $t->string('dataset', 32);
            $t->unsignedBigInteger('n')->default(0);
            $t->primary(['connect_source_id', 'dataset']);
        });

        if (! Schema::hasTable('fabric_person_keys')) Schema::create('fabric_person_keys', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id')->unique();
            $t->text('secret');
            $t->timestamps();
        });

        if (! Schema::hasTable('fabric_keep_rules')) Schema::create('fabric_keep_rules', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('dataset', 32);
            $t->unsignedInteger('version');
            $t->unsignedInteger('days')->nullable();        // null = يبقى بلا نهاية
            $t->string('why', 300);
            $t->uuid('set_by')->nullable();
            $t->dateTime('set_at');
            $t->unique(['company_id', 'dataset', 'version'], 'fabric_keep_rules_once');
        });
    }

    public function down(): void
    {
        foreach (['fabric_keep_rules', 'fabric_person_keys', 'fabric_turns', 'fabric_records'] as $table) Schema::dropIfExists($table);
    }

    private function exact(\Illuminate\Database\Schema\ColumnDefinition $column): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $column->collation('utf8mb4_bin');
    }
};
