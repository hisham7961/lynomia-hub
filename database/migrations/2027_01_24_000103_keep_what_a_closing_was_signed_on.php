<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * أرصدةُ دفاتر أودو يومَ الإقفال كما كانت حين اعتُمد (E-070): نسخةٌ لكلِّ اعتماد، ولا تُبدَّل بعده. وبرقم شركة المصدر والحساب في
 * أودو لا بصفوف المرآة، فلا يمحوها مسحُ المستورد.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('books_closing_versions')) {
            Schema::create('books_closing_versions', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('closing_id')->unique();
                $t->uuid('company_id');
                $t->date('through');
                $t->unsignedSmallInteger('number');
                $t->string('currency_code', 3)->nullable();
                $t->unsignedInteger('accounts')->nullable();      // null = لم تُحفظ، والسببُ بجانبها
                $t->string('reason', 300)->nullable();
                $t->string('note', 500)->nullable();
                $t->decimal('off_by', 24, 6)->nullable();         // مجموعُ الأرصدة: غيرُ الصفر دفاترُ لا تتوازن
                $t->text('sources')->nullable();                  // «الاتصال:رقمُ الشركة في أودو» لكلِّ ما قيس، ولو بلا رصيد
                $t->char('digest', 64)->nullable();               // بصمةُ السطور: تُعرف بها إن مُسّت
                $t->string('source_through', 40)->nullable();
                $t->dateTime('taken_at');
                $t->timestamps();
                $t->unique(['company_id', 'through', 'number'], 'books_closing_version_number');
            });
        }
        if (Schema::hasTable('books_closing_balances')) return;
        Schema::create('books_closing_balances', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('version_id');
            $t->uuid('connection_id');
            $t->unsignedBigInteger('source_odoo_id');             // رقمُ شركة المصدر في أودو
            $t->unsignedBigInteger('account_odoo_id');            // صفر = سطورٌ بلا حساب
            $t->string('code', 64)->nullable();
            $t->string('name', 255);
            $t->string('kind', 64)->nullable();
            $t->decimal('balance', 24, 6);                        // مدينٌ ناقص دائن
            $t->unique(['version_id', 'connection_id', 'source_odoo_id', 'account_odoo_id'], 'books_closing_balance_account');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('books_closing_balances');
        Schema::dropIfExists('books_closing_versions');
    }
};
