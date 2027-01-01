<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** سرُّ المحاولة الذي أرسله الهاتفُ مع التدوير، تجزئةً: من أعاده فهو الهاتفُ نفسُه وقد ضاع عنه الردّ */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('mobile_sessions', 'attempt_hash')) return;
        Schema::table('mobile_sessions', fn (Blueprint $t) => $t->char('attempt_hash', 64)->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('mobile_sessions', 'attempt_hash')) Schema::table('mobile_sessions', fn (Blueprint $t) => $t->dropColumn('attempt_hash'));
    }
};
