<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\Schema;

/**
 * **بماذا يُقرأ حساب، وأيُّ مضيفٍ يُسأل، وما تغيّر، وما يُثبت أنّ موصلاً يقرأ، ومن أوقف القراءة.**
 *
 * - `connect_secrets`: مختومة. والسرُّ المسحوبُ يذهب ختمُه ويبقى صفُّه.
 * - `connect_hosts` و`connect_storages`: لا يُسأل مضيفٌ لم يسمّه بيانُ Hub قبل أن يقول شخصٌ «نعم».
 * - `connect_changes`: يُزاد عليه ولا يُعدَّل، ولا سرَّ فيه.
 * - `connect_evidence`: ما رآه شخصٌ وأكّده، لبيانٍ بعينه (`manifest_digest`).
 * - `connect_stops`: إيقافُ حسابٍ أو مزوّدٍ أو مجالٍ أو شركة، و`company_id` فارغاً للتنصيب كلِّه.
 *
 * الأعمدةُ `live_*` و`waits` قيمتُها قائمةٌ ما دام الصفُّ قائماً وnull بعده: فريدٌ جزئيٌّ يعمل على المحرّكين.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_03_080000 و081000، و2027_08_04_091000، و2027_08_13_090000،
 * و2027_08_14_090000، و2027_08_29_090000
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->add('connect_accounts', [
            'rights_allowed' => fn (Blueprint $t) => $t->json('rights_allowed')->nullable(),          // ما قال المزوّدُ إنّ الحقَّ يبلغه ووافق عليه شخص
            'proven_at' => fn (Blueprint $t) => $t->dateTime('proven_at')->nullable(),                // قُرئت به صفحةٌ بهذا الحقّ وهذه الإعدادات وهذه النسخة
            'version_before' => fn (Blueprint $t) => $t->unsignedInteger('version_before')->nullable(),
        ]);
        $this->add('connect_sources', [
            'held_back_at' => fn (Blueprint $t) => $t->dateTime('held_back_at')->nullable(),          // مُسنَدٌ ولا يُقرأ حتى يُرى من جديد
            'held_back_why' => fn (Blueprint $t) => $t->string('held_back_why', 20)->nullable(),
            'held_before' => fn (Blueprint $t) => $t->json('held_before')->nullable(),                // متى كان لهذه الشركة من قبل
        ]);

        if (! Schema::hasTable('connect_secrets')) Schema::create('connect_secrets', function (Blueprint $t) {
            $t->id();
            $this->ofAnAccount($t);
            $t->string('key', 40);
            $t->string('live_key', 40)->nullable();
            $t->text('sealed')->nullable();
            $t->json('scopes')->nullable();                 // null = لم يُقل، وليس «لا شيء»
            $t->dateTime('ends_at')->nullable();
            $t->dateTime('given_at')->nullable();
            $t->uuid('given_by')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->string('ended_why', 64)->nullable();
            $t->timestamps();
            $t->unique(['connect_account_id', 'live_key'], 'connect_secrets_once');
            $t->index('ends_at');
        });

        if (! Schema::hasTable('connect_hosts')) Schema::create('connect_hosts', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('host', 253);
            $t->string('live_host', 253)->nullable();
            $t->string('why', 500);
            $t->string('state', 12)->default('asked');      // asked|approved|refused|taken_back
            $t->dateTime('asked_at')->nullable();
            $t->uuid('asked_by');
            $t->dateTime('decided_at')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamps();
            $t->unique(['company_id', 'live_host'], 'connect_hosts_once');
        });

        if (! Schema::hasTable('connect_storages')) Schema::create('connect_storages', function (Blueprint $t) {
            $t->id();
            $this->ofAnAccount($t);
            $t->string('host', 253);
            $t->string('state', 12)->default('asked');
            $t->unsignedTinyInteger('waits')->nullable();   // 1 ما دام ينتظر: لا ينتظر لحسابٍ إلا واحد
            $t->dateTime('seen_at')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->uuid('decided_by')->nullable();
            $t->timestamps();
            $t->unique(['connect_account_id', 'host'], 'connect_storages_once');
            $t->unique(['connect_account_id', 'waits'], 'connect_storages_one_waits');
        });

        if (! Schema::hasTable('connect_changes')) Schema::create('connect_changes', function (Blueprint $t) {
            $t->id();
            $this->ofAnAccount($t);
            $t->string('what', 32);
            $t->string('state_before', 16)->nullable();
            $t->string('state_after', 16);
            $t->json('facts')->nullable();                  // رموزٌ وأعدادٌ وأسماءُ إعدادات. لا سرَّ ولا جزءَ من سرّ
            $t->uuid('by')->nullable();
            $t->dateTime('at')->nullable();
            $t->index(['connect_account_id', 'id']);
        });

        if (! Schema::hasTable('connect_evidence')) Schema::create('connect_evidence', function (Blueprint $t) {
            $t->id();
            $this->ofAnAccount($t);
            $t->string('provider', 64);
            $t->unsignedInteger('manifest_version');
            $t->char('manifest_digest', 64);
            $t->string('kind', 8);                          // sandbox|live
            $t->string('dataset', 40);
            $t->unsignedInteger('rows');
            $t->dateTime('seen_at')->nullable();
            $t->uuid('confirmed_by');
            $t->dateTime('confirmed_at')->nullable();
            $t->timestamps();
            $t->index(['company_id', 'provider', 'manifest_digest'], 'connect_evidence_of');
        });

        if (! Schema::hasTable('connect_stops')) Schema::create('connect_stops', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id')->nullable();             // null = التنصيبُ كلُّه
            $t->string('scope', 8);                         // company|account|provider|area
            $t->uuid('connect_account_id')->nullable();
            $t->string('provider', 64)->nullable();
            $t->string('area', 32)->nullable();
            $t->string('live_key', 191)->nullable()->unique();
            $t->string('why', 500);
            $t->dateTime('until')->nullable();              // null = حتى يقول شخصٌ إنّها تمضي
            $t->dateTime('stopped_at')->nullable();
            $t->uuid('stopped_by');
            $t->dateTime('lifted_at')->nullable();
            $t->uuid('lifted_by')->nullable();
            $t->string('lifted_why', 500)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'lifted_at']);
        });
    }

    public function down(): void
    {
        foreach (['connect_stops', 'connect_evidence', 'connect_changes', 'connect_storages', 'connect_hosts', 'connect_secrets'] as $table) Schema::dropIfExists($table);
        foreach (['connect_sources' => ['held_back_at', 'held_back_why', 'held_before'], 'connect_accounts' => ['rights_allowed', 'proven_at', 'version_before']] as $table => $columns) {
            foreach ($columns as $column) if (Schema::hasColumn($table, $column)) Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
        }
    }

    /** @param array<string, \Closure(Blueprint): ColumnDefinition> $columns */
    private function add(string $table, array $columns): void
    {
        foreach ($columns as $name => $column) if (! Schema::hasColumn($table, $name)) Schema::table($table, fn (Blueprint $t) => $column($t));
    }

    private function ofAnAccount(Blueprint $t): void
    {
        $t->uuid('company_id')->index();
        $t->uuid('connect_account_id')->index();
    }
};
