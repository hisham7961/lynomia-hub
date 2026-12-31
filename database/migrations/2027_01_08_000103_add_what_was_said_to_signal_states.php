<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما كان يقوله السطرُ يومَ أُجِّل أو أُقِرَّ به: ما جدّ بعده لم يؤجّله أحد. والفارغُ تصرّفٌ أقدمُ من العمود */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('signal_states') || Schema::hasColumn('signal_states', 'said')) return;
        Schema::table('signal_states', fn (Blueprint $t) => $t->json('said')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('signal_states', 'said')) Schema::table('signal_states', fn (Blueprint $t) => $t->dropColumn('said'));
    }
};
