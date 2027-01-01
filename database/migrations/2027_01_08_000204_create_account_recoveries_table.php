<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** استردادُ حسابٍ ذي صلاحية بشخصين (`App\Support\Access\Recovery\Recoveries`). والحسابُ مغلقٌ حتى `users.recovering_until` */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_recoveries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('user_id', 64)->index();
            $t->string('state', 12)->index();
            $t->string('email', 190);                       // إلى أين أُرسل: ما وافق عليه الثاني
            $t->string('opened_by', 64)->nullable()->index();   // فارغٌ: من سطر الأوامر على الخادم
            $t->string('reason', 500);
            $t->string('checked', 500);                     // كيف تحقّق أنه هو
            $t->string('approved_by', 64)->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->timestamp('works_at')->nullable();          // لا يعمل الرابطُ قبله
            $t->timestamp('stands_until')->nullable();
            $t->string('link_hash', 64)->nullable()->unique();
            $t->string('stop_hash', 64)->nullable()->unique();
            $t->text('secret')->nullable();                 // سرُّ الخطوتين الجديد، معمّى، ويُمحى بانتهائها
            $t->unsignedSmallInteger('tries')->default(0);
            $t->string('ended_by', 64)->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('ended_reason', 500)->nullable();
            $t->timestamps();
        });
        Schema::table('users', fn (Blueprint $t) => $t->timestamp('recovering_until')->nullable());
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('recovering_until'));
        Schema::dropIfExists('account_recoveries');
    }
};
