<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** إقفالُ دفاتر شركةٍ حتى يوم: من طلبه، ومن اعتمده، ومن أعاد الفتحَ ولماذا (E-070). صفٌّ لكلِّ طلب، ولا يُمحى */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('books_closings')) return;
        Schema::create('books_closings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->date('through');
            $t->string('state', 12);               // asked|closed|refused|withdrawn|reopened
            $t->string('note', 500)->nullable();
            $t->uuid('asked_by');
            $t->dateTime('asked_at');
            $t->uuid('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->string('decision_reason', 500)->nullable();
            $t->uuid('reopened_by')->nullable();
            $t->dateTime('reopened_at')->nullable();
            $t->string('reopen_reason', 500)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->timestamp('updated_at')->nullable();
            $t->index(['company_id', 'state', 'through'], 'books_closings_lock');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('books_closings');
    }
};
