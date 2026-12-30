<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * فهرسان لقراءة الدفتر. الأوّلُ يحمل كلَّ ما تجمعه القوائمُ والأعمار، فتُقرأ منه بلا رجوعٍ إلى الصفوف؛
 * والثاني يعرف عملاتِ الدفتر بقفزةٍ بدل المرور عليه كلِّه. الأزمنةُ قبلَهما وبعدَهما في docs/integration/premier/batches/07-finance2.md
 */
return new class extends Migration {
    private const INDEXES = [
        'odoo_ledger_balances' => ['odoo_company_id', 'state', 'account_odoo_id', 'entry_day', 'removed_at', 'debit', 'credit', 'due_day', 'partner_odoo_id', 'odoo_id', 'move_odoo_id'],
        'odoo_ledger_currency' => ['odoo_company_id', 'currency_code'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => $cols) {
            if (! Schema::hasIndex('odoo_ledger_lines', $name)) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->index($cols, $name));
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::INDEXES) as $name) {
            if (Schema::hasIndex('odoo_ledger_lines', $name)) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->dropIndex($name));
        }
    }
};
