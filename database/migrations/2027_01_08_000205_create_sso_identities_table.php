<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** حسابٌ عند مزوّد الدخول ربطه صاحبُه بحسابه هنا (`App\Support\Access\Sso`). بمعرّفه عند المزوّد لا ببريده */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sso_identities')) Schema::create('sso_identities', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('user_id', 64)->index();
            $t->string('issuer', 190);
            // بصمةُ المزوّد والمعرّف: المقارنةُ في MySQL لا تفرّق بين الحرف الكبير والصغير، والمعرّفُ يفرّق
            $t->string('subject_hash', 64)->nullable()->unique();   // والمفكوكُ بلا بصمة: يبقى صفُّه ولا يدخل به أحد
            $t->string('hint', 120)->nullable();            // بريدُه هناك مختصراً، ليعرفه صاحبُه
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sso_identities');
    }
};
