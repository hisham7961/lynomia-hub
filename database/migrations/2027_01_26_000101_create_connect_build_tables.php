<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * موصلٌ يُكتب هنا: مسودّتُه وهي تُكتب، ونسخُه بعد أن سُلِّمت.
 *
 * `told` و`lines` و`proven` نصوصٌ لا أعمدةُ JSON: البصمةُ تُحسب على ترتيب المفاتيح، وMySQL تعيد ترتيبَها.
 * والأعمدةُ `waits_key` و`live_key` و`open_key` تحمل المفتاحَ ما دام الصفُّ كذلك، فلا ينتظر ولا يقوم ولا يُكتب لموصلٍ إلا واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_12_090000_a_connector_is_written_here_in_versions.php
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('connect_manifests')) Schema::create('connect_manifests', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('key', 64);
            $t->unsignedInteger('version');
            $t->longText('told');
            $t->char('digest', 64);
            $t->string('state', 12)->default('waiting');    // waiting|in_force|replaced|left|refused|withdrawn|stopped
            $t->string('waits_key', 64)->nullable();
            $t->string('live_key', 64)->nullable();
            $t->string('because', 300);
            $t->json('authors');
            $t->longText('proven')->nullable();             // ما جُرّب على مثال: أعدادٌ وبصمات، لا صفَّ فيها
            $t->uuid('written_by');
            $t->dateTime('written_at')->nullable();
            $t->unsignedInteger('over')->nullable();        // النسخةُ التي قورنت بها حين اعتُمدت
            $t->char('approved_digest', 64)->nullable();    // بصمةُ ما رآه من اعتمد
            $t->uuid('decided_by')->nullable();
            $t->dateTime('decided_at')->nullable();
            $t->string('decided_why', 300)->nullable();
            $t->uuid('shared_by')->nullable();
            $t->dateTime('shared_at')->nullable();
            $t->timestamps();
            $t->unique(['key', 'version'], 'connect_manifests_version');
            $t->unique('waits_key', 'connect_manifests_one_waits');
            $t->unique('live_key', 'connect_manifests_one_in_force');
            $t->index(['company_id', 'state'], 'connect_manifests_of');
            $t->index('shared_at', 'connect_manifests_shared');
        });

        if (! Schema::hasTable('connect_proposals')) Schema::create('connect_proposals', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('key', 64);
            $t->string('open_key', 64)->nullable();
            $t->string('came_from', 12);                    // person|contract|description|pages|version
            $t->string('state', 10)->default('open');       // open|written|dropped
            $t->longText('told');
            $t->longText('lines')->nullable();
            $t->longText('left_out')->nullable();
            $t->longText('proven')->nullable();
            $t->json('authors');
            $t->unsignedBigInteger('follows_id')->nullable();
            $t->unsignedBigInteger('became_id')->nullable();
            $t->unsignedInteger('lock_version')->default(1);
            $t->uuid('created_by');
            $t->timestamps();
            $t->unique('open_key', 'connect_proposals_one_open');
            $t->index(['company_id', 'state'], 'connect_proposals_of');
            $t->index('key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connect_proposals');
        Schema::dropIfExists('connect_manifests');
    }
};
