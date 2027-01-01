<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** صفٌّ واحدٌ يمسكه من يُرقِّم عرضاً حتى يُودِعه، وآخرُ رقمٍ أُخذ (`Quote::takeDocNo`) */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('quote_numbers')) Schema::create('quote_numbers', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
            $t->string('last', 300)->nullable();
        });
        DB::table('quote_numbers')->insertOrIgnore(['id' => 1]);
    }

    public function down(): void
    {
        Schema::dropIfExists('quote_numbers');
    }
};
