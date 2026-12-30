<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** صفٌّ واحدٌ لكل نتيجةٍ تُعالَج: مفتاحُه الفريد يمنع مهمّتين من نقرتين، ويشير إلى آخر مهمّةٍ فُتحت لها. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('remediation_links')) return;
        Schema::create('remediation_links', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->string('origin_key', 191);
            $t->string('kind', 24);
            $t->string('module', 60)->nullable();
            $t->string('record_id', 64)->nullable();
            $t->uuid('company_id')->nullable()->index();
            $t->uuid('task_id')->nullable()->index();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique('origin_key', 'rl_origin_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('remediation_links');
    }
};
