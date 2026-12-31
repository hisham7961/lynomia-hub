<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * نوعُ حساب الإيراد أو المصروف كما قاله إنسان (E-056). بمعرّف الاتصال ورقم الحساب في أودو لا بصفِّ المرآة: مسحُ المستورد
 * وإعادةُ استيراده لا يمحوان ما قيل.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('books_account_kinds')) return;
        Schema::create('books_account_kinds', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->uuid('connection_id');
            $t->unsignedBigInteger('account_odoo_id');
            $t->string('side', 8);                 // income|expense: حسابٌ نُقل في أودو إلى القسم الآخر يعود غيرَ مصنَّف
            $t->string('kind', 40);
            $t->string('note', 300)->nullable();
            $t->uuid('given_by')->nullable();
            $t->dateTime('given_at')->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->unique(['company_id', 'connection_id', 'account_odoo_id'], 'books_account_kind_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('books_account_kinds');
    }
};
