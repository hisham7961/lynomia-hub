<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما يربط خيارين: أحدُهما يكفي، أو يلزم أحدُهما الآخر، أو هما شيءٌ واحد. وخيارٌ كُتب بدلَ خيار */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('strategic_capital_ties')) Schema::create('strategic_capital_ties', function (Blueprint $t) {
            $t->id();
            $t->uuid('first_id')->index();
            $t->uuid('second_id')->index();
            $t->string('kind', 10);                  // either | needs (الأوّلُ يلزمه الثاني) | same
            $t->string('note', 300)->nullable();
            $t->uuid('made_by');
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
        });
        if (Schema::hasTable('strategic_capital_options') && ! Schema::hasColumn('strategic_capital_options', 'replaces')) Schema::table('strategic_capital_options', fn (Blueprint $t) => $t->uuid('replaces')->nullable());
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
