<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * التخطيط: أساسُ المؤشّر ونسخُه على جدول الموازنات القائم، وحدُّ النقد، والتجاربُ المحفوظة. إضافةٌ محضة: `basis` فارغٌ في كلِّ
 * موازنةٍ قائمة، فتبقى كما كانت. ولا جدولَ للمتوقَّع: يُحسب من مصدره كلَّ مرّة.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['basis' => 24, 'basis_key' => 80] as $c => $len) {
            if (! Schema::hasColumn('budgets', $c)) Schema::table('budgets', fn (Blueprint $t) => $t->string($c, $len)->nullable());
        }
        // موازنةٌ واحدةٌ لكلِّ شركةٍ وأساسٍ وسنةٍ ماليّة. والمحذوفةُ يُفرَّغ مفتاحُها فلا تحجزه
        if (! Schema::hasIndex('budgets', 'budgets_basis_key')) Schema::table('budgets', fn (Blueprint $t) => $t->unique('basis_key', 'budgets_basis_key'));

        // عادةُ السداد تستثني ما أُغلق بإشعار: تُبلغ الإشعاراتُ بنوعها بدل قراءة صفِّ كلِّ دفعة
        if (! Schema::hasIndex('odoo_ledger_lines', 'odoo_ledger_types')) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->index(['connection_id', 'move_type', 'odoo_id'], 'odoo_ledger_types'));

        if (! Schema::hasTable('budget_versions')) {
            Schema::create('budget_versions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('budget_id');
                $t->unsignedInteger('number');
                $t->string('state', 16);                  // draft|submitted|approved
                $t->string('note', 300)->nullable();
                $t->date('holds_from')->nullable();       // أوّلُ شهرٍ تسري فيه، ويُكتب عند الاعتماد
                $t->uuid('created_by')->nullable();
                $t->json('authors')->nullable();          // كلُّ من كتب فيها: لا يعتمدها أحدُهم
                $t->uuid('submitted_by')->nullable();
                $t->dateTime('submitted_at')->nullable();
                $t->uuid('decided_by')->nullable();
                $t->dateTime('decided_at')->nullable();
                $t->string('returned_why', 300)->nullable();
                $t->string('fingerprint', 64)->nullable();   // ما رآه من اعتمد
                $t->timestamps();
                $t->unique(['budget_id', 'number'], 'budget_versions_number');
            });
        }
        if (! Schema::hasTable('budget_months')) {
            Schema::create('budget_months', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('version_id');
                $t->date('month');
                $t->decimal('amount', 16, 3);
                $t->decimal('quantity', 16, 3)->nullable();
                $t->timestamps();
                $t->unique(['version_id', 'month'], 'budget_months_month');
            });
        }
        if (! Schema::hasTable('planning_cash_floors')) {
            Schema::create('planning_cash_floors', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('company_id')->unique('planning_cash_floors_company');
                $t->decimal('amount', 16, 3);
                $t->string('currency', 3);
                $t->uuid('set_by')->nullable();
                $t->timestamps();
            });
        }
        if (! Schema::hasTable('planning_trials')) {
            Schema::create('planning_trials', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('company_id');
                $t->uuid('user_id');
                $t->string('name', 80);
                $t->json('levers');                       // المقابضُ وحدَها: الناتجُ يُحسب من جديدٍ عند كلِّ فتح
                $t->timestamps();
                $t->index(['user_id', 'company_id', 'created_at'], 'planning_trials_mine');
            });
        }
    }

    public function down(): void
    {
        // بلا أساسها يقرؤها ما قبلَ هذه الهجرة سقفَ إنفاق: تُنقل إلى المحذوفات ولا تُمحى
        if (Schema::hasColumn('budgets', 'basis')) DB::table('budgets')->whereNotNull('basis')->whereNull('deleted_at')->update(['deleted_at' => now()]);
        foreach (['planning_trials', 'planning_cash_floors', 'budget_months', 'budget_versions'] as $t) Schema::dropIfExists($t);
        if (Schema::hasIndex('odoo_ledger_lines', 'odoo_ledger_types')) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->dropIndex('odoo_ledger_types'));
        if (Schema::hasIndex('budgets', 'budgets_basis_key')) Schema::table('budgets', fn (Blueprint $t) => $t->dropUnique('budgets_basis_key'));
        foreach (['basis', 'basis_key'] as $c) if (Schema::hasColumn('budgets', $c)) Schema::table('budgets', fn (Blueprint $t) => $t->dropColumn($c));
    }
};
