<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** مستشارٌ من خارج المنشأة: ارتباطُه بموضوعٍ واحدٍ من شركةٍ واحدة، وما سُلِّم إليه من أوراق، وما سُئل عنه، وكلُّ ورقةٍ فتحها */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('adviser_engagements')) Schema::create('adviser_engagements', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->uuid('user_id')->nullable();                      // يُفتح حسابُه يومَ يُعتمد لا يومَ يُطلب
            $t->string('name', 160);
            $t->string('email', 190);
            $t->string('discipline', 20);
            $t->string('subject_type', 20);
            $t->uuid('subject_id');
            $t->string('title', 200);                             // ما يراه هو عنواناً، لا اسمُ السجلّ
            $t->string('purpose', 500);
            $t->date('starts_on');
            $t->date('ends_on');                                  // آخرُ يومٍ له
            $t->string('state', 12);
            $t->uuid('asked_by')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('ended_reason', 300)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'state'], 'adviser_eng_company_idx');
            $t->index(['user_id', 'state'], 'adviser_eng_user_idx');
            $t->index(['subject_type', 'subject_id'], 'adviser_eng_subject_idx');
        });

        if (! Schema::hasTable('adviser_shares')) Schema::create('adviser_shares', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('engagement_id');
            $t->uuid('attachment_id');
            $t->string('label', 200);                             // ما يراه هو اسماً للورقة
            $t->string('checksum', 64)->nullable();               // ما سُلِّم بعينه
            $t->boolean('may_download')->default(false);
            $t->boolean('may_read')->default(true);               // تُطبع عليها العلامةُ فتُعرض في الصفحة
            $t->boolean('is_privileged')->default(false);         // سُلِّمت وهي سريةٌ مهنياً، بسببها
            $t->string('reason', 300)->nullable();
            $t->string('state', 12);
            $t->uuid('shared_by')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamp('decided_at')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('ended_reason', 300)->nullable();
            $t->timestamps();
            $t->index(['engagement_id', 'state'], 'adviser_shares_eng_idx');
            $t->index('attachment_id', 'adviser_shares_att_idx');
        });

        if (! Schema::hasTable('adviser_questions')) Schema::create('adviser_questions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('engagement_id');
            $t->string('kind', 12);                               // question | opinion
            $t->text('body');                                     // السؤال، أو ما كتبه مع رأيه
            $t->uuid('asked_by')->nullable();
            $t->text('answer')->nullable();
            $t->timestamp('answered_at')->nullable();
            $t->uuid('attachment_id')->nullable();                // ملفُّ الرأي
            $t->boolean('repeats')->default(false);               // محتواه كان في النظام قبله: سريٌّ هو، ولا تنتقل السريةُ إلى ما قبله
            $t->timestamp('withdrawn_at')->nullable();
            $t->timestamps();
            $t->index(['engagement_id', 'kind'], 'adviser_questions_eng_idx');
        });

        if (! Schema::hasTable('adviser_openings')) Schema::create('adviser_openings', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('engagement_id');
            $t->uuid('share_id');
            $t->uuid('attachment_id');
            $t->uuid('user_id');
            $t->string('how', 12);                                // read | download
            $t->string('ip', 60)->nullable();
            $t->string('device', 200)->nullable();
            $t->timestamp('created_at')->nullable();
            $t->index(['engagement_id', 'created_at'], 'adviser_openings_eng_idx');
        });
    }

    public function down(): void
    {
        foreach (['adviser_openings', 'adviser_questions', 'adviser_shares', 'adviser_engagements'] as $t) Schema::dropIfExists($t);
    }
};
