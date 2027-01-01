<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** الحملاتُ وكلفتُها وما رُبط بها من فواتير، والتجاربُ وما عُدّ فيها. لا يُنسخ إليها مبلغُ فاتورةٍ ولا اسمُ عميل */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('marketing_campaigns')) Schema::create('marketing_campaigns', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->string('name', 200);
            $t->string('place', 120)->nullable();
            $t->string('goal', 500)->nullable();
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->decimal('planned', 18, 3)->nullable();
            $t->string('currency', 3);
            $t->unsignedInteger('lock_version')->default(0);
            $t->uuid('written_by')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'starts_on'], 'marketing_campaigns_company_idx');
        });
        if (! Schema::hasTable('marketing_costs')) Schema::create('marketing_costs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('campaign_id');
            $t->date('spent_on');
            $t->decimal('amount', 18, 3);                         // بعملة الحملة، قبل الضريبة
            $t->string('note', 300);
            $t->uuid('written_by')->nullable();
            $t->uuid('removed_by')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->timestamps();
            $t->index(['campaign_id', 'removed_at'], 'marketing_costs_campaign_idx');
        });
        if (! Schema::hasTable('marketing_links')) Schema::create('marketing_links', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('campaign_id');
            $t->string('side', 4);                                // cost · sale
            $t->uuid('fin_document_id');
            // المستندُ نفسُه ما دام الربطُ قائماً، ثم فراغ: لا تأخذه حملتان
            $t->uuid('live_key')->nullable()->unique('marketing_links_live');
            $t->uuid('linked_by')->nullable();
            $t->uuid('removed_by')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->timestamps();
            $t->index(['campaign_id', 'removed_at'], 'marketing_links_campaign_idx');
        });
        if (! Schema::hasTable('marketing_experiments')) Schema::create('marketing_experiments', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->uuid('campaign_id')->nullable();
            $t->string('title', 200);
            $t->string('question', 500);
            $t->string('changed', 500);
            $t->string('measure', 16);
            $t->unsignedInteger('least_people');                  // لكلِّ مجموعة، يُقال قبل البدء ولا يتغيّر بعده
            $t->string('control', 8);                             // chance · chosen
            $t->string('control_how', 500);
            $t->unsignedTinyInteger('left_out_percent')->nullable();
            $t->date('starts_on');
            $t->date('ends_on');
            $t->string('state', 8)->default('draft');             // draft · running · ended · read
            $t->unsignedInteger('shown_people')->nullable();
            $t->unsignedInteger('shown_results')->nullable();
            $t->unsignedInteger('out_people')->nullable();
            $t->unsignedInteger('out_results')->nullable();
            $t->string('conclusion', 1000)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->uuid('written_by')->nullable();
            $t->timestamp('planned_at')->nullable();
            $t->timestamp('begun_at')->nullable();
            $t->date('planned_until')->nullable();                // آخرُ يومٍ كما كُتب، إن أُنهيت في غيره
            $t->uuid('read_by')->nullable();
            $t->timestamp('read_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'starts_on'], 'marketing_experiments_company_idx');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
