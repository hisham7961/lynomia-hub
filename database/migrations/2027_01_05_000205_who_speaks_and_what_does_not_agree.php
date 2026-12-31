<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **من يتكلم عن كلِّ نوع، وأين لا يتفق طرفان.**
 *
 * - `fabric_authorities`: قرارٌ من يومٍ إلى يوم: من يُعتمد قولُه في نوعِ حقيقةٍ عند شركة. كلُّ قرارٍ نسخة، والأحدثُ يأخذ
 *   أيّامَه ممّا قبله. وبلا أصواتٍ في `fabric_authority_voices` قرارٌ بألا يتكلم أحد.
 * - `reconciliation_cases`: حالةٌ لكلِّ شيءٍ لا يقول طرفاه الشيءَ نفسَه، أو ليومٍ من مصدرٍ تنتظر حقائقُه الشيءَ نفسَه.
 *   و`reconciliation_steps` كلُّ ما جرى لها ومن فعله. ولا تُصحَّح بها حقيقة.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_0{6_090000,7_090000}_*.php (`fabric_cases` ⇒ `reconciliation_cases`)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fabric_authorities')) Schema::create('fabric_authorities', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('fact', 24);
            $t->unsignedInteger('version');
            $t->date('from_day');
            $t->date('to_day')->nullable();                  // null = حتى قرارٍ آخر
            $t->string('because', 500);
            $t->json('compared')->nullable();                // الأرقامُ قبله وبعده كما رآها من قرّر
            $t->uuid('made_by');
            $t->dateTime('made_at', 6);
            $t->unique(['company_id', 'fact', 'version'], 'fabric_authorities_once');
        });

        if (! Schema::hasTable('fabric_authority_voices')) Schema::create('fabric_authority_voices', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->unsignedBigInteger('fabric_authority_id');
            $t->uuid('connect_source_id');
            $t->unsignedSmallInteger('place');               // ما ذكره اثنان منهم يُحسب بقول الأسبق
            $t->unique(['fabric_authority_id', 'connect_source_id'], 'fabric_authority_voices_once');
            $t->index('connect_source_id');
        });

        if (! Schema::hasTable('reconciliation_cases')) Schema::create('reconciliation_cases', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('kind', 16);                          // order_books|order_payment|payout_parts|payout_bank
            $t->string('about', 12);                         // orders|payouts|movements
            $t->uuid('connect_source_id');
            $this->exact($t->string('about_key', 200));      // رقمُه عند مصدره، أو `day:2027-01-05`
            $t->char('currency', 3);
            $t->string('state', 9);                          // open|reopened|explained|settled|accepted
            $t->string('reason', 24);
            $t->decimal('expected', 20, 6)->nullable();
            $t->decimal('observed', 20, 6)->nullable();      // null = لم يُرَ شيء، وليس صفراً
            $t->decimal('difference', 20, 6);
            $t->json('parts');                               // ما يُعرف أنه يفسّر الفرق
            $t->json('evidence');
            $t->unsignedInteger('counted')->default(1);
            $t->date('on_day');
            $t->date('due_on')->nullable();
            $t->char('mark', 32);
            $t->unsignedInteger('lock_version')->default(1); // من قرّر على ما تغيّر بعده يُردّ
            $t->dateTime('opened_at', 6);
            $t->dateTime('moved_at', 6);
            $t->dateTime('closed_at', 6)->nullable();
            $t->uuid('accepted_by')->nullable();
            $t->string('why', 500)->nullable();
            $t->unique(['company_id', 'kind', 'connect_source_id', 'about', 'about_key', 'currency'], 'reconciliation_cases_once');
            $t->index(['company_id', 'state', 'kind', 'on_day'], 'reconciliation_cases_open');
        });

        if (! Schema::hasTable('reconciliation_steps')) Schema::create('reconciliation_steps', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->unsignedBigInteger('reconciliation_case_id');
            $t->string('what', 9);                           // opened|moved|explained|settled|reopened|accepted
            $t->string('state', 9);
            $t->string('reason', 24);
            $t->decimal('expected', 20, 6)->nullable();
            $t->decimal('observed', 20, 6)->nullable();
            $t->uuid('made_by')->nullable();                 // null = المطابقةُ نفسُها
            $t->string('why', 500)->nullable();
            $t->dateTime('made_at', 6);
            $t->index(['reconciliation_case_id', 'id'], 'reconciliation_steps_of_case');
        });

        // طلبٌ ⇒ الشيءُ الذي يقوم عليه، بلا جمعِ نصٍّ في السؤال
        if (! Schema::hasIndex('fabric_entity_links', 'fabric_entity_links_of_source')) Schema::table('fabric_entity_links', function (Blueprint $t) {
            $t->index(['connect_source_id', 'kind', 'live_key'], 'fabric_entity_links_of_source');
        });
    }

    public function down(): void
    {
        foreach (['reconciliation_steps', 'reconciliation_cases', 'fabric_authority_voices', 'fabric_authorities'] as $table) Schema::dropIfExists($table);
        if (Schema::hasTable('fabric_entity_links') && Schema::hasIndex('fabric_entity_links', 'fabric_entity_links_of_source')) Schema::table('fabric_entity_links', function (Blueprint $t) {
            $t->dropIndex('fabric_entity_links_of_source');
        });
    }

    private function exact(ColumnDefinition $column): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $column->collation('utf8mb4_bin');
    }
};
