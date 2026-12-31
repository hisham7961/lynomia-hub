<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **أيُّ الأشياء واحد**: بيعٌ في متجرٍ وأمرُه في أودو، وصنفٌ في متجرين.
 *
 * - `fabric_entities`: الشيءُ نفسُه. ما صار جزءاً من آخرَ يبقى ويقول أين ذهب.
 * - `fabric_entity_links`: مفتاحٌ عند مصدرٍ أو في مرآة أودو، ومعه لماذا يقوم على هذا الشيء. رابطٌ أو سؤالٌ أو رفض. لا
 *   يُمحى صفٌّ: ينتهي ويُكتب غيرُه. و`live_key` وحدَه يمنع أن يقوم المفتاحُ على شيئين.
 * - `fabric_entity_changes`: كلُّ قرارٍ بما أنهى وما بدأ، فيُرجَع عنه. بلا `made_by` = قاعدة.
 *
 * ما لا رابطَ له ولا سؤالَ عنه لا صفَّ له هنا.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_05_090000_which_things_are_one.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fabric_entities')) Schema::create('fabric_entities', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('kind', 16);                          // order|product|customer
            $t->string('state', 8)->default('stands');       // stands|joined
            $t->unsignedBigInteger('joined_into_id')->nullable();
            $t->unsignedInteger('lock_version')->default(1); // من قرّر على ما تغيّر بعده يُردّ
            $t->dateTime('made_at', 6);
            $t->index(['company_id', 'kind', 'state']);
            $t->index('joined_into_id');
        });

        if (! Schema::hasTable('fabric_entity_links')) Schema::create('fabric_entity_links', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('kind', 16);
            $t->unsignedBigInteger('fabric_entity_id');
            $t->string('origin', 43);                        // source:<مصدر> أو odoo:<اتصال>
            $t->uuid('connect_source_id')->nullable();       // null = في مرآة أودو
            $this->exact($t->string('key', 200));
            $t->string('state', 8);                          // linked|proposed|rejected|undone
            $t->string('way', 8);                            // number|code|rule|orders|person
            $t->string('rule', 40);
            $t->unsignedSmallInteger('rule_version')->default(1);
            $t->string('sureness', 8);                       // certain|likely|weak
            $t->json('evidence');
            $t->json('against');
            $t->char('mark', 32);                            // ما كان المفتاحُ يقوله عن نفسه
            $t->json('told');                                // ومن وُجد به، بما كان يقوله
            $t->decimal('worth', 20, 6)->nullable();
            $t->char('currency', 3)->nullable();
            $t->uuid('decided_by')->nullable();
            $t->dateTime('decided_at', 6)->nullable();
            $t->string('why', 500)->nullable();
            $t->dateTime('valid_from', 6);
            $t->dateTime('valid_to', 6)->nullable();
            $this->exact($t->string('live_key', 200)->nullable());
            $t->unique(['company_id', 'kind', 'origin', 'live_key'], 'fabric_entity_links_once');
            $t->index(['fabric_entity_id', 'state', 'valid_to'], 'fabric_entity_links_of_thing');
            $t->index(['company_id', 'kind', 'state', 'valid_to'], 'fabric_entity_links_open');
            $t->index(['company_id', 'kind', 'origin', 'key'], 'fabric_entity_links_of_key');
        });

        if (! Schema::hasTable('fabric_entity_changes')) Schema::create('fabric_entity_changes', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('kind', 16);
            $t->unsignedBigInteger('fabric_entity_id');
            $t->unsignedBigInteger('other_entity_id')->nullable();
            $t->string('act', 8);                            // link|reject|join|split|undo
            $t->json('ended');
            $t->json('begun');
            $t->string('why', 500);
            $t->uuid('made_by')->nullable();
            $t->dateTime('made_at', 6);
            $t->unsignedBigInteger('undone_by_id')->nullable();
            $t->index(['company_id', 'kind', 'id'], 'fabric_entity_changes_of_company');
            $t->index('fabric_entity_id');
            $t->index('other_entity_id');
        });
    }

    public function down(): void
    {
        foreach (['fabric_entity_changes', 'fabric_entity_links', 'fabric_entities'] as $table) Schema::dropIfExists($table);
    }

    private function exact(ColumnDefinition $column): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $column->collation('utf8mb4_bin');
    }
};
