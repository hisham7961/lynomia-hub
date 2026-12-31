<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما كان يراه صاحبُ الطلب حين حُفظ ردُّه، بصمةً: إن تغيّر أُعيد الردُّ بلا قيمه */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('idempotency_keys', 'rights')) return;
        Schema::table('idempotency_keys', fn (Blueprint $t) => $t->char('rights', 64)->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('idempotency_keys', 'rights')) Schema::table('idempotency_keys', fn (Blueprint $t) => $t->dropColumn('rights'));
    }
};
