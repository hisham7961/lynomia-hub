<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * من وضع كلمةَ مرور غيره ولم يبدّلها صاحبُها بعد، ومن فتح الحساب (D-006 · D-035).
 * وما سبق هذه الهجرةَ يبقى فارغاً: لم يُكتب من فتحه ولا من وضع كلمتَه، فلا يُمنع أحدٌ بظنّ.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_04_13_090000_who_made_an_account_and_who_knows_its_password.php
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->uuid('made_by')->nullable();
            $t->uuid('password_set_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['made_by', 'password_set_by']));
    }
};
