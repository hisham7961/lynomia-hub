<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2026_12_30_092000 و2026_12_30_093000
 *
 * الكيانُ القانونيّ، وربطُه بشركات Hub، والحقائقُ المؤرَّخة عنه أو عن الشركة، ومن أُعطي الوصولَ إليه باسمه.
 * بياناتُ `companies` تبقى حيث هي، ولا جدولَ ثانياً لحقائق ملفِّ الشركة.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('legal_entities')) Schema::create('legal_entities', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('kind', 12)->default('registered');       // registered · planned
            $t->string('status', 12)->default('draft');          // draft · active · dormant · suspended · liquidating · dissolved
            $t->string('name_ar', 200)->nullable();
            $t->string('name_en', 200)->nullable();
            $t->string('country', 2);
            $t->string('place', 120)->nullable();                // المكانُ المنظِّم داخل الدولة: إمارةٌ أو منطقةٌ حرّة
            $t->string('form', 60)->nullable();
            $t->string('registration_no', 96)->nullable();
            $t->string('tax_no', 96)->nullable();
            $t->string('currency', 3)->nullable();
            $t->date('formed_on')->nullable();
            $t->date('dissolved_on')->nullable();
            $t->text('notes')->nullable();
            $t->uuid('created_by')->nullable();
            $t->index(['country', 'registration_no'], 'legal_entities_number_idx');
            $t->timestamps();
        });

        if (! Schema::hasTable('legal_entity_companies')) Schema::create('legal_entity_companies', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legal_entity_id');
            $t->uuid('company_id');
            $t->string('state', 10)->default('proposed');        // proposed · verified · refused · ended
            // الشركةُ نفسُها ما دام الربطُ حيّاً، ثم فراغ: فلا ربطَين حيَّين لشركة، ويبقى ما انتهى
            $t->uuid('live_key')->nullable()->unique('legal_entity_companies_live');
            $t->string('basis', 500)->nullable();                // على ماذا استند من اقترحه
            $t->uuid('created_by')->nullable();
            $t->uuid('verified_by')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->timestamp('ended_at')->nullable();
            $t->string('end_reason', 500)->nullable();
            $t->index(['legal_entity_id', 'state'], 'legal_entity_companies_entity_idx');
            $t->index(['company_id', 'state'], 'legal_entity_companies_company_idx');
            $t->timestamps();
        });

        if (! Schema::hasTable('legal_entity_facts')) Schema::create('legal_entity_facts', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legal_entity_id')->nullable();             // عن كيانٍ أو عن شركة، أحدهما فقط
            $t->uuid('company_id')->nullable();
            $t->string('fact_key', 40);                          // معلَنٌ في `App\Support\Law\Facts\FactKey`
            $t->longText('value');                               // معمّى بمفتاح التطبيق
            $t->string('provenance', 10);                        // observed · asserted · proposed · verified
            $t->date('effective_from');
            $t->date('effective_to')->nullable();
            $t->string('source_module', 40)->nullable();
            $t->uuid('source_id')->nullable();
            $t->string('source_note', 500)->nullable();
            $t->uuid('created_by')->nullable();
            $t->uuid('verified_by')->nullable();
            $t->timestamp('verified_at')->nullable();
            $t->uuid('closed_by')->nullable();
            $t->string('closing_note', 500)->nullable();
            $t->timestamp('withdrawn_at')->nullable();           // كُتبت خطأً، ولم تكن صحيحةً قطّ
            $t->uuid('superseded_by_id')->nullable();
            $t->index(['legal_entity_id', 'fact_key', 'effective_from'], 'legal_entity_facts_entity_idx');
            $t->index(['company_id', 'fact_key', 'effective_from'], 'legal_entity_facts_company_idx');
            $t->index('superseded_by_id', 'legal_entity_facts_after_idx');
            $t->timestamps();
        });

        if (! Schema::hasTable('legal_entity_grants')) Schema::create('legal_entity_grants', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('legal_entity_id');
            $t->uuid('user_id');
            $t->string('kind', 12)->default('colleague');        // colleague · creator، ويُضاف إليها «مستشار»
            $t->json('areas')->nullable();                       // ما فوق القراءة: private · write
            $t->string('purpose', 500);
            $t->date('starts_on')->nullable();
            $t->date('ends_on')->nullable();                     // آخرُ يوم
            $t->uuid('granted_by')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->uuid('revoked_by')->nullable();
            $t->string('revoked_reason', 500)->nullable();
            $t->uuid('replaces_id')->nullable();
            // `كيان:شخص` ما لم تُسحب، ثم فراغ: منحةٌ قائمةٌ واحدة، والسابقاتُ محفوظة
            $t->string('live_key', 80)->nullable()->unique('legal_entity_grants_live');
            $t->index(['user_id', 'revoked_at'], 'legal_entity_grants_user_idx');
            $t->index('legal_entity_id', 'legal_entity_grants_entity_idx');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md): لا هدمَ في الرجوع
    }
};
