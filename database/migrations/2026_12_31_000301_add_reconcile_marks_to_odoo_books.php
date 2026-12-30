<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * علامتا أودو لحسابات التعليق: `reconcile` على الحساب، و`suspense_account_id` على دفتر البنك. و`null` = لم تُقرأ بعد.
 * إضافةٌ محضة؛ وما استُورد قبلها يُعاد جلبُه مرّةً (نسخةُ القراءة في `ReadModels`).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('odoo_accounts', 'reconcile')) Schema::table('odoo_accounts', fn (Blueprint $t) => $t->boolean('reconcile')->nullable());
        if (! Schema::hasColumn('odoo_journals', 'suspense_account_odoo_id')) Schema::table('odoo_journals', fn (Blueprint $t) => $t->unsignedBigInteger('suspense_account_odoo_id')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('odoo_accounts', 'reconcile')) Schema::table('odoo_accounts', fn (Blueprint $t) => $t->dropColumn('reconcile'));
        if (Schema::hasColumn('odoo_journals', 'suspense_account_odoo_id')) Schema::table('odoo_journals', fn (Blueprint $t) => $t->dropColumn('suspense_account_odoo_id'));
    }
};
