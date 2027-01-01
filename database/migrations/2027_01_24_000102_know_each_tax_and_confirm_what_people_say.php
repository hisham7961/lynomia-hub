<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - `odoo_taxes`: كلُّ ضريبةٍ في أودو بنوعها ونسبتها (B-020). وعلى سطر الدفتر ما حُسبت عليه وحصّتُها، لتُقابَل بنسبتها.
 * - `books_confirmed_choices`: ما يقوله إنسانٌ في ضريبةٍ أو في حساب (B-020 · E-056) ويعتمده شخصٌ ثانٍ. صفٌّ لكلِّ قول، ولا
 *   يُمحى صفّ. وبمعرّف الاتصال ورقمه في أودو لا بصفِّ المرآة: مسحُ المستورد لا يمحو ما قيل.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('odoo_taxes')) {
            Schema::create('odoo_taxes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('connection_id');
                $t->unsignedBigInteger('odoo_id');
                $t->uuid('odoo_company_id');
                $t->string('name', 255);
                $t->string('side', 12)->nullable();          // sale|purchase|none
                $t->string('shape', 16)->nullable();         // percent|division|fixed|group|code
                $t->decimal('rate', 16, 4)->nullable();      // نسبةٌ مئويّة، أو مبلغٌ للوحدة في `fixed`
                $t->boolean('included')->nullable();         // أهي داخلةٌ في السعر؟ وnull = لم يقله أودو
                $t->unsignedBigInteger('group_odoo_id')->nullable();
                $t->string('group_name', 255)->nullable();
                $t->boolean('active')->default(true);
                $t->unsignedSmallInteger('transform_version')->default(1);
                $t->dateTime('source_write_utc')->nullable();
                $t->dateTime('synced_at')->nullable();
                $t->dateTime('removed_at')->nullable();
                $t->timestamps();
                $t->unique(['connection_id', 'odoo_id']);
                $t->index('odoo_company_id');
            });
        }
        if (! Schema::hasColumn('odoo_ledger_lines', 'tax_base')) {
            // كما في ٠٠٠١٠١: عمودٌ فارغٌ لا يُقال إنه قُرئ
            foreach (['transform_version', 'complete_version'] as $c) {
                if (Schema::hasColumn('odoo_sync_cursors', $c)) DB::table('odoo_sync_cursors')->where(fn ($q) => $q->where('entity', 'ledger')->orWhere('entity', 'like', 'ledger@%'))->where($c, '>=', 3)->update([$c => 2]);
            }
            Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->decimal('tax_base', 24, 6)->nullable());
        }
        if (! Schema::hasColumn('odoo_ledger_lines', 'tax_share_odoo_id')) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->unsignedBigInteger('tax_share_odoo_id')->nullable());
        if (Schema::hasTable('books_confirmed_choices')) return;
        Schema::create('books_confirmed_choices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->uuid('connection_id');
            $t->string('subject', 8);                        // tax|role
            $t->unsignedBigInteger('subject_odoo_id');
            $t->string('choice', 40);                        // none = لا شيءَ ممّا في القائمة
            $t->string('facts', 80);                         // ما كان يقوله أودو فيه حين اختير: إن تبدّل سقط الاختيار
            $t->string('shown', 500);                        // اسمُه ورمزُه وما قيل عنه حين اقتُرح: إن تبدّل قبل الاعتماد سُئل من جديد
            $t->string('note', 300)->nullable();
            $t->string('state', 12);                         // asked|confirmed|refused|withdrawn|replaced
            $t->uuid('asked_by')->nullable();
            $t->dateTime('asked_at');
            $t->uuid('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->string('decision_note', 300)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'subject', 'state'], 'books_choice_company_state');
            $t->index(['company_id', 'connection_id', 'subject', 'subject_odoo_id'], 'books_choice_subject');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('books_confirmed_choices');
        Schema::dropIfExists('odoo_taxes');
        foreach (['tax_base', 'tax_share_odoo_id'] as $c) if (Schema::hasColumn('odoo_ledger_lines', $c)) Schema::table('odoo_ledger_lines', fn (Blueprint $t) => $t->dropColumn($c));
    }
};
