<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ما يلزم استيرادَ الدفاتر والمخزون والمشتريات، والمطابقةَ مع أودو:
 *
 * - المؤشّر: `absent_at` نموذجٌ غيرُ مثبّت في تلك القاعدة (ليس عطلاً)، و`transform_version` كي يُعاد جلبُ
 *   ما استُورد قبل أن يُقرأ منه حقلٌ جديد.
 * - المُمسَك: شركتُه متى عُرفت، فلا يُقال لشركةٍ إن رقمها ناقصٌ بصفّ غيرها.
 * - `odoo_checks`: نتيجةُ مقارنة شهرٍ مغلقٍ بما يقوله أودو. صفٌّ واحدٌ لكلِّ (شركة، مقياس، شهر).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->add('odoo_sync_cursors', 'transform_version', fn (Blueprint $t) => $t->unsignedSmallInteger('transform_version')->default(1));
        $this->add('odoo_sync_cursors', 'absent_at', fn (Blueprint $t) => $t->dateTime('absent_at')->nullable());
        $this->add('odoo_sync_rejects', 'odoo_company_id', fn (Blueprint $t) => $t->uuid('odoo_company_id')->nullable());
        // أسماءُ الأطراف تُجلب لمن ورد في الدفتر: الفهرسُ يجعل السؤالَ عنهم قراءةَ رؤوسه لا مسحَ الدفتر
        if (! Schema::hasIndex('odoo_ledger_lines', 'odoo_ledger_partner')) {
            Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->index(['connection_id', 'partner_odoo_id'], 'odoo_ledger_partner'));
        }
        if (Schema::hasTable('odoo_checks')) return;
        Schema::create('odoo_checks', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('connection_id');
            $t->uuid('odoo_company_id');
            $t->string('measure', 24);                       // orders|invoices|ledger
            $t->date('from_day');
            $t->date('to_day');
            $t->string('status', 16);                        // agrees|differs|moved|unavailable
            $t->string('reason', 300)->nullable();
            $t->unsignedInteger('source_count')->nullable();
            $t->unsignedInteger('mirror_count')->nullable();
            $t->json('totals')->nullable();                  // [{key, source, mirror}] نصوصٌ عشريّة لكلِّ عملة
            $t->unsignedInteger('missing')->default(0);      // في أودو وليست عندنا
            $t->unsignedInteger('extra')->default(0);        // عندنا وليست في أودو
            $t->unsignedInteger('changed')->default(0);      // في الجانبين بمبلغين
            $t->dateTime('complete_through_utc')->nullable();// ما كان مستورداً لحظةَ المقارنة
            $t->dateTime('checked_at');
            $t->timestamps();
            $t->unique(['odoo_company_id', 'measure', 'from_day'], 'odoo_check_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odoo_checks');
        if (Schema::hasIndex('odoo_ledger_lines', 'odoo_ledger_partner')) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->dropIndex('odoo_ledger_partner'));
        foreach (['odoo_sync_cursors' => ['transform_version', 'absent_at'], 'odoo_sync_rejects' => ['odoo_company_id']] as $table => $cols) {
            foreach ($cols as $c) if (Schema::hasColumn($table, $c)) Schema::table($table, fn (Blueprint $t) => $t->dropColumn($c));
        }
    }

    private function add(string $table, string $col, callable $shape): void
    {
        if (! Schema::hasColumn($table, $col)) Schema::table($table, $shape);
    }
};
