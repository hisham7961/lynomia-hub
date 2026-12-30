<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ما يعرضه المنافسُ وأسعارُه. المنافسُ نفسُه سجلُّ `competitors` القائم، وهنا أصنافُه، ولكلِّ صنفٍ أسعارُه بأيامها.
 * ما كُتب في حقول السعر في السجل يبقى مكانَه: لا يومَ له، فلا يُنقل.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_06_08_090000_what_a_competitor_offers_and_asks_is_kept_by_the_day.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('competitor_items')) {
            Schema::create('competitor_items', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('company_id');                 // الشركةُ التي تتابعه: المنافسُ نفسُه بلا عمود شركة
                $t->uuid('competitor_id');
                $t->string('name', 200);
                $t->string('size', 80)->nullable();     // كما يكتبه هو: 100 مل، خمسة مستخدمين
                $t->string('period', 10)->default('once');
                $t->string('country', 60)->nullable();  // أين يُعرض بهذا السعر
                $t->string('url', 500)->nullable();
                $t->string('state', 10)->default('shown');   // shown | gone | dropped
                $t->date('state_on')->nullable();
                $t->char('same_key', 40)->unique();     // الاسمُ والحجمُ والمدةُ والبلد: لا صنفَ مرتين
                // ما ربطه إنسانٌ من سجلاتنا، وما كان عليه الاثنان يومَ ربطهما
                $t->string('our_module', 20)->nullable();
                $t->uuid('our_id')->nullable();
                $t->decimal('our_qty', 12, 3)->nullable();
                $t->decimal('their_qty', 12, 3)->nullable();
                $t->string('unit', 30)->nullable();
                $t->string('link_note', 300)->nullable();
                $t->char('link_print', 64)->nullable();
                $t->uuid('linked_by')->nullable();
                $t->timestamp('linked_at')->nullable();
                $t->uuid('created_by')->nullable();
                $t->timestamps();
                $t->index(['company_id', 'competitor_id'], 'ci_company_rival_idx');
                $t->index(['our_module', 'our_id'], 'ci_ours_idx');
            });
        }
        if (! Schema::hasTable('competitor_prices')) {
            Schema::create('competitor_prices', function (Blueprint $t) {
                $t->id();                               // تزايديّ: سعران في يومٍ واحد يُرتَّبان بما كُتب آخراً
                $t->uuid('item_id');
                $t->uuid('company_id');
                $t->decimal('amount', 18, 3);
                $t->char('currency', 3);
                $t->string('kind', 10)->default('list');     // list | offer | from
                $t->string('tax', 10)->default('unknown');   // included | excluded | unknown
                $t->date('starts_on')->nullable();
                $t->date('ends_on')->nullable();
                $t->date('seen_on');
                $t->string('url', 500);
                $t->string('note', 500)->nullable();
                $t->uuid('seen_by');
                $t->timestamp('withdrawn_at')->nullable();
                $t->uuid('withdrawn_by')->nullable();
                $t->string('withdrawn_why', 300)->nullable();
                $t->timestamps();
                $t->index(['item_id', 'seen_on'], 'cp_item_day_idx');
                $t->index(['company_id', 'seen_on'], 'cp_company_day_idx');
            });
        }
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
