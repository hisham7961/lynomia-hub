<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations (user_company_permissions) — محمولاً على وحدات Hub وأفعالها.
 *
 * فعلٌ يُزاد لشخصٍ في شركةٍ بعينها فوق دوره. الجدولُ يولد فارغاً فلا يتغيّر ما يفعله أحد، وحذفُه لا يفتح شيئاً: يزول ما زِيد.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_company_permissions')) return;

        Schema::create('user_company_permissions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->uuid('company_id');
            $t->string('module', 40);
            $t->text('ops');                              // قائمةُ الأفعال: ["e","approve"]
            $t->dateTime('starts_at');
            $t->dateTime('ends_at')->nullable();          // آخرُ لحظةٍ تصحّ فيها، والفارغُ إلى أن تُسحب
            $t->string('reason', 500);
            $t->uuid('granted_by');
            $t->dateTime('revoked_at')->nullable();
            $t->uuid('revoked_by')->nullable();
            $t->string('revoked_reason', 500)->nullable();
            $t->timestamps();
            $t->index(['user_id', 'revoked_at'], 'user_company_permissions_user_idx');
            $t->index(['company_id', 'module'], 'user_company_permissions_company_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_company_permissions');
    }
};
