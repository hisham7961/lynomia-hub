<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * الأمرُ وراء الفاتورة كما يربطه أودو نفسُه (E-051): سطرُ أمر البيع على بند الفاتورة، وسطرُ أمر الشراء على سطر الدفتر.
 *
 * وعلى المؤشّر: `complete_version` نسخةُ آخر قراءةٍ اكتملت، فلا يصير ما قُرئ مجهولاً وهو يُعاد لحقلٍ جديد، و`lacks` ما لم
 * تعلنه القاعدةُ من حقول الربط: تطبيقٌ غيرُ مثبّت أو حقلٌ لا يراه مستخدمُ القراءة.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->unread('invoice_lines', 'odoo_invoice_lines', 'sale_line_odoo_ids', 2);
        $this->unread('ledger', 'odoo_ledger_lines', 'purchase_line_odoo_id', 3);
        // null = لم يقله أودو، و'' = قال إنه بلا أمر، وإلا فأرقامٌ بفواصل
        $this->add('odoo_invoice_lines', 'sale_line_odoo_ids', fn (Blueprint $t) => $t->text('sale_line_odoo_ids')->nullable());
        // الرقمُ وحدَه حين يكون واحداً، وهو الغالب: يُضمّ به في القاعدة
        $this->add('odoo_invoice_lines', 'sale_line_odoo_id', fn (Blueprint $t) => $t->unsignedBigInteger('sale_line_odoo_id')->nullable());
        $this->add('odoo_ledger_lines', 'purchase_line_odoo_id', fn (Blueprint $t) => $t->unsignedBigInteger('purchase_line_odoo_id')->nullable());
        $this->add('odoo_sync_cursors', 'complete_version', fn (Blueprint $t) => $t->unsignedSmallInteger('complete_version')->nullable());
        $this->add('odoo_sync_cursors', 'lacks', fn (Blueprint $t) => $t->string('lacks', 120)->nullable());
        if (! Schema::hasIndex('odoo_ledger_lines', 'odoo_ledger_purchase_line')) {
            Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->index(['odoo_company_id', 'purchase_line_odoo_id'], 'odoo_ledger_purchase_line'));
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('odoo_ledger_lines', 'odoo_ledger_purchase_line')) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->dropIndex('odoo_ledger_purchase_line'));
        foreach (['odoo_invoice_lines' => ['sale_line_odoo_ids', 'sale_line_odoo_id'], 'odoo_ledger_lines' => ['purchase_line_odoo_id'], 'odoo_sync_cursors' => ['complete_version', 'lacks']] as $table => $cols) {
            foreach ($cols as $c) if (Schema::hasColumn($table, $c)) Schema::table($table, fn (Blueprint $t) => $t->dropColumn($c));
        }
    }

    /**
     * العمودُ يُضاف فارغاً: مؤشّرٌ يقول إنه قُرئ بنسخته (رُجع عن هذه الهجرة ثم أُعيدت) يُعاد إلى ما قبلها، فيُقرأ من جديد ويبقى مجهولاً
     * حتى يُقرأ. وإلا قيل عن فاتورةٍ وراءها أمرٌ إنها بلا أمر. وقبل إضافة العمود: إن انقطعت الهجرةُ بينهما أُعيدت كاملة.
     */
    private function unread(string $entity, string $table, string $col, int $since): void
    {
        if (! Schema::hasTable('odoo_sync_cursors') || Schema::hasColumn($table, $col)) return;
        $of = fn () => DB::table('odoo_sync_cursors')->where(fn ($q) => $q->where('entity', $entity)->orWhere('entity', 'like', $entity . '@%'));
        $of()->where('transform_version', '>=', $since)->update(['transform_version' => $since - 1]);
        if (Schema::hasColumn('odoo_sync_cursors', 'complete_version')) $of()->where('complete_version', '>=', $since)->update(['complete_version' => $since - 1]);
    }

    private function add(string $table, string $col, callable $shape): void
    {
        if (! Schema::hasColumn($table, $col)) Schema::table($table, $shape);
    }
};
