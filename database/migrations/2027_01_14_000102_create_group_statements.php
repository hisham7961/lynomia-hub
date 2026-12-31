<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** قوائمُ المجموعة: ما اختاره إنسانٌ لإعدادها، وقيودُها، وجهاتُ الاتصال التي هي شركاتٌ عندنا، وما اعتُمد مجمَّداً بمدخلاته */
return new class extends Migration
{
    public function up(): void
    {
        // نسخةٌ كاملةٌ عند كلِّ تغيير، والأخيرةُ هي القائمة
        if (! Schema::hasTable('company_group_setups')) Schema::create('company_group_setups', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('group_id');
            $t->unsignedInteger('version');
            $t->string('currency', 3);
            $t->string('flow_rate', 20);
            $t->string('equity_rate', 20);
            $t->string('basis', 500);                 // من قال بهذا الاختيار: مدقّقٌ أو سياسةٌ مكتوبة
            $t->longText('investments');              // الشركة ⇒ أفي دفاتر من يملكها حسابُ استثمارٍ فيها
            $t->longText('lines');                    // بنودٌ زادتها المجموعة
            $t->longText('accounts');                 // حسابٌ ⇒ بند
            $t->uuid('made_by');
            $t->timestamps();
            $t->unique(['group_id', 'version'], 'group_setup_version');
        });
        if (! Schema::hasTable('company_group_entries')) Schema::create('company_group_entries', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('group_id')->index();
            $t->string('kind', 20);
            $t->string('title', 200);
            $t->date('from_day');
            $t->date('to_day')->nullable();           // فراغُه: قائمٌ من ذلك اليوم في كلِّ فترة
            $t->string('currency', 3);
            $t->longText('lines');
            $t->uuid('subject_id')->nullable();       // الشركةُ المستثمَرُ فيها
            $t->text('note')->nullable();
            $t->uuid('document_id')->nullable();
            $t->uuid('made_by');
            $t->uuid('withdrawn_by')->nullable();
            $t->timestamp('withdrawn_at')->nullable();
            $t->string('withdraw_reason', 300)->nullable();
            $t->timestamps();
        });
        if (! Schema::hasTable('intercompany_contacts')) Schema::create('intercompany_contacts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('connection_id');
            $t->unsignedBigInteger('partner_odoo_id');
            $t->uuid('company_id')->index();
            $t->boolean('is_it');                     // أهي هذه الشركة؟
            $t->string('note', 300)->nullable();
            $t->uuid('said_by');
            $t->string('live_key', 120)->nullable()->unique('intercompany_contact_live');
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->timestamps();
            $t->index(['connection_id', 'partner_odoo_id'], 'intercompany_contact_partner');
        });
        if (! Schema::hasTable('company_group_runs')) Schema::create('company_group_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('group_id')->index();
            $t->date('from_day');
            $t->date('to_day');
            $t->string('state', 20);
            $t->longText('content');                  // نصٌّ لا JSON: ترتيبُه من بصمته
            $t->string('hash', 64);
            $t->longText('hands');                    // من أعدّها وكتب قيودَها
            $t->text('note')->nullable();
            $t->uuid('prepared_by');
            $t->timestamp('prepared_at')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_reason', 500)->nullable();
            $t->timestamp('replaced_at')->nullable();
            $t->string('live_key', 120)->nullable()->unique('group_run_live');   // منتظرةٌ واحدةٌ ومعتمدةٌ واحدةٌ لكلِّ فترة
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
