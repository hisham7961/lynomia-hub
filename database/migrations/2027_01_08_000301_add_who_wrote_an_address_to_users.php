<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * من كتب بريدَ حسابٍ لغيره يصله رابطُ «نسيت كلمة المرور»، فهو كمن وضع كلمتَه (`App\Support\Access\AccountHands`).
 * وما سبق هذه الهجرةَ يبقى فارغاً: لم يُكتب من غيّره، فلا يُمنع أحدٌ بظنّ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->uuid('email_set_by')->nullable();              // من كتب البريدَ القائم لصاحب الحساب
            $t->timestamp('email_settled_at')->nullable();     // متى اختار صاحبُه كلمتَه من داخل حسابه بعد ذلك
            $t->uuid('password_link_by')->nullable();          // من كتب البريدَ الذي وصله رابطُ الكلمة القائمة
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['email_set_by', 'email_settled_at', 'password_link_by']));
    }
};
