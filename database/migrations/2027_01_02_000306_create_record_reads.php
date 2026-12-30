<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **من قرأ السجلَّ الحساس** (D-032): قيدٌ واحدٌ لكلِّ شخصٍ وسجلٍّ في الساعة، والفهرسُ الفريدُ هو ما يضمنه لا الشيفرة.
 * يحمل أبوابَ القراءة وأسماءَ الحقول، ولا قيمةَ حقلٍ واحدة. ولا يُكتب فيه شيءٌ حتى تُختار وحدةٌ (`audit.read_modules`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('record_reads')) return;
        Schema::create('record_reads', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->uuid('user_id');
            $t->string('module', 40);
            $t->uuid('record_id');
            $t->dateTime('read_hour');          // أوّلُ الساعة: مفتاحُ «مرّةً في الساعة»
            $t->dateTime('first_at');
            $t->string('doors', 120);
            $t->text('fields')->nullable();
            $t->unique(['user_id', 'module', 'record_id', 'read_hour'], 'record_reads_once_uq');
            $t->index(['module', 'record_id', 'read_hour'], 'record_reads_record_idx');
            $t->index('read_hour', 'record_reads_hour_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_reads');
    }
};
