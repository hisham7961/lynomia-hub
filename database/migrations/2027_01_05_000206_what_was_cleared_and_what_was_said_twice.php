<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **ما أزالته مدّةُ الحفظ، وما ناقض فيه مصدرٌ نفسَه.**
 *
 * - `fabric_cleared`: أوّلُ يومٍ بقي كلُّه، لكلِّ شركةٍ ونوع. ما قبله لا يُقال عنه «لم يُطلب فيه شيء»، ولا «لم يُدفع».
 *   ولا يعود إلى الوراء: مدّةٌ أطولُ اختيرت بعده لا تعيد ما ذهب.
 * - `fabric_conflicts`: حالتان أعطاهما المصدرُ للحظةٍ واحدة. أسماءُ ما اختلفتا فيه لا قيمُه.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('fabric_cleared')) Schema::create('fabric_cleared', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->string('dataset', 32);
            $t->date('before_day');
            $t->dateTime('cleared_at');
            $t->unique(['company_id', 'dataset'], 'fabric_cleared_once');
        });

        if (! Schema::hasTable('fabric_conflicts')) Schema::create('fabric_conflicts', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connect_source_id');
            $t->string('dataset', 32);
            $key = $t->string('key', 191);
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $key->collation('utf8mb4_bin');
            $t->dateTime('at', 6);
            $t->unsignedBigInteger('earlier_record');
            $t->unsignedBigInteger('later_record');          // القائمة
            $t->json('fields');
            $t->dateTime('noted_at', 6);
            $t->unique(['earlier_record', 'later_record'], 'fabric_conflicts_once');
            $t->index(['connect_source_id', 'dataset', 'key'], 'fabric_conflicts_of_thing');
            $t->index(['company_id', 'noted_at'], 'fabric_conflicts_of_company');
        });
    }

    public function down(): void
    {
        foreach (['fabric_conflicts', 'fabric_cleared'] as $table) Schema::dropIfExists($table);
    }
};
