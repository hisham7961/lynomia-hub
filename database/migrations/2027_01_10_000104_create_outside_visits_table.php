<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (C-049) سطرٌ لكلِّ زيارةٍ إلى صفحةٍ خارج Hub: أين ومتى وما الردّ، بلا محتواها. يُمحى بعد `Door::KEEP_DAYS` */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outside_visits')) return;
        Schema::create('outside_visits', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('purpose', 40);
            $t->string('url', 500);
            $t->string('final_url', 500)->nullable();
            $t->unsignedTinyInteger('hops')->default(0);
            $t->string('result', 40);
            $t->unsignedSmallInteger('http_status')->nullable();
            $t->unsignedInteger('bytes')->default(0);
            $t->unsignedInteger('ms')->default(0);
            $t->timestamp('created_at')->nullable()->index('outside_visits_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outside_visits');
    }
};
