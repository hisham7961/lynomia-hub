<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2026_12_30_094000_create_legal_rule_packs.php وما بعدها
 *
 * قواعدُ كلِّ دولةٍ ومصادرُها ونسخُها، ومن هو مؤهَّلٌ لمراجعتها. تُولد فارغة: لا نصَّ قانونٍ ولا نسبةَ ولا موعدَ في الشيفرة.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('law_packs')) Schema::create('law_packs', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('country', 2)->unique('law_packs_country');
            $t->uuid('created_by')->nullable();
            $t->timestamps();
        });

        if (! Schema::hasTable('law_sources')) Schema::create('law_sources', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('pack_id');
            $t->string('kind', 20);                              // law · regulation · decision · guide · other
            $t->string('title', 300);
            $t->string('issuer', 200)->nullable();
            $t->string('reference', 120)->nullable();            // رقمُه وسنتُه كما عند جهته
            $t->date('published_on')->nullable();
            $t->string('url', 700)->nullable();
            $t->uuid('created_by')->nullable();
            $t->json('hands')->nullable();                       // كلُّ من كتب فيه
            $t->index('pack_id', 'law_sources_pack_idx');
            $t->timestamps();
        });

        if (! Schema::hasTable('law_rules')) Schema::create('law_rules', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('pack_id');
            $t->unsignedInteger('no');                           // رقمُها في دولتها، لا يُعاد استعمالُه
            $t->string('kind', 20);                              // معلَنٌ في `App\Support\Law\Rules\RuleKinds`
            $t->uuid('created_by')->nullable();
            $t->unique(['pack_id', 'no'], 'law_rules_no');
            $t->timestamps();
        });

        if (! Schema::hasTable('law_rule_versions')) Schema::create('law_rule_versions', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('rule_id');
            $t->unsignedInteger('no');
            $t->string('state', 12)->default('draft');           // draft · signed · active · superseded · withdrawn
            $t->string('title', 200);
            $t->text('statement');                               // القاعدةُ بكلامٍ يُقرأ
            $t->json('expression')->nullable();
            $t->json('inputs')->nullable();                      // ما يُسأل عنه ساعةَ التقييم وليس في الملف
            $t->json('outcome')->nullable();
            $t->json('cases')->nullable();
            $t->json('cites')->nullable();
            $t->date('in_force_from')->nullable();
            $t->date('in_force_to')->nullable();                 // آخرُ يوم
            $t->date('capped_to')->nullable();                   // أنهتها نسخةٌ بعدها إلى هذا اليوم
            $t->json('hands')->nullable();                       // كلُّ من كتب في هذه النسخة
            $t->uuid('created_by')->nullable();
            $t->uuid('signed_by')->nullable();
            $t->timestamp('signed_at')->nullable();
            $t->json('signed_as')->nullable();                   // صفتُه ورقمُ ترخيصه يومَ وقّع
            $t->uuid('qualified_id')->nullable();
            $t->string('digest', 64)->nullable();                // ما وُقّع عليه
            $t->json('signed_texts')->nullable();                // المصدرُ ⇒ بصمةُ نصِّه ساعةَ التوقيع (`law_source_texts`)، أو null: لم تكن صفحتُه مقروءة
            $t->uuid('approved_by')->nullable();
            $t->timestamp('approved_at')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 500)->nullable();
            $t->timestamp('review_at')->nullable();              // تحتاج نظراً: تغيّر مصدرُها أو سقط مؤهَّلُها
            $t->string('review_why', 500)->nullable();
            $t->unique(['rule_id', 'no'], 'law_rule_versions_no');
            $t->index(['state', 'rule_id'], 'law_rule_versions_state_idx');
            $t->timestamps();
        });

        if (! Schema::hasTable('law_qualified')) Schema::create('law_qualified', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id');
            $t->string('country', 2);
            $t->string('title', 120);                            // صفتُه: محامٍ مرخَّص، مستشارٌ ضريبي
            $t->string('body', 200);                             // الجهةُ التي رخّصته
            $t->string('licence_no', 96);
            $t->date('starts_on');
            $t->date('ends_on')->nullable();                     // آخرُ يوم
            $t->uuid('recorded_by')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->uuid('revoked_by')->nullable();
            $t->string('revoked_reason', 500)->nullable();
            $t->index(['country', 'user_id'], 'law_qualified_user_idx');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
