<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** مجموعةُ الشركات وأعضاؤها بتواريخهم. ونِسبُ الملكية لا تُكتب هنا: تُقرأ من سجلِّ ملّاك الكيان في يومها */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('company_groups')) Schema::create('company_groups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 120);
            $t->uuid('created_by');
            $t->uuid('archived_by')->nullable();
            $t->timestamp('archived_at')->nullable();
            $t->string('archive_reason', 300)->nullable();
            $t->timestamps();
        });
        if (! Schema::hasTable('company_group_members')) Schema::create('company_group_members', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('group_id')->index();
            $t->uuid('company_id')->index();
            $t->boolean('is_head')->default(false);
            $t->date('from_day');
            $t->date('to_day')->nullable();                    // آخرُ يومٍ فيها
            $t->string('basis', 300)->nullable();              // كيف تسيطر عليها المجموعة
            $t->uuid('added_by');
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 300)->nullable();
            $t->uuid('withdrawn_by')->nullable();              // كُتبت خطأً، فلم تكن عضواً
            $t->timestamp('withdrawn_at')->nullable();
            $t->string('withdraw_reason', 300)->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
