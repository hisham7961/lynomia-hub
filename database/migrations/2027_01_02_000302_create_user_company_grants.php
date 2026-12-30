<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations (user_legal_entity_access) — محمولاً على شركات Hub.
 *
 * منحُ شركةٍ بموعد فوق `users.companies`. الجدولُ يولد فارغاً، فلا يتغيّر ما يراه أحدٌ من القائمين.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_company_grants')) return;

        Schema::create('user_company_grants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('company_id');
            $t->dateTime('starts_at');
            $t->dateTime('ends_at');                       // آخرُ لحظةٍ تصحّ فيها
            $t->string('reason', 500);
            $t->uuid('granted_by');
            $t->dateTime('revoked_at')->nullable();
            $t->uuid('revoked_by')->nullable();
            $t->string('revoked_reason', 500)->nullable();
            $t->dateTime('lifted_at')->nullable();         // رُفع القيدُ عن صاحبها: لا تعود تقيّده
            $t->uuid('lifted_by')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'lifted_at'], 'user_company_grants_user_idx');
            $t->index(['ends_at', 'revoked_at'], 'user_company_grants_open_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_company_grants');
    }
};
