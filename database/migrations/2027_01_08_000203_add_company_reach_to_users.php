<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** أيرى الحسابُ كلَّ الشركات أم ما كُتب له منها؟ كان الفراغُ يعني «الكلّ». ولا يتغيّر اليومَ ما يراه أحد: الفارغُ يُكتب له «الكلّ» والمحدَّدُ محدَّد */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('company_reach', 10)->nullable();
            $t->timestamp('company_reach_at')->nullable();
            $t->string('company_reach_by', 64)->nullable();
            $t->timestamp('company_reach_ok_at')->nullable();
            $t->string('company_reach_ok_by', 64)->nullable();
        });

        // يُقرأ في PHP كما تقرؤه `hub_company_ids`: `[]` و`null` و`[""]` كلُّها فراغ. وبلا كاتبٍ ولا موعد: لم يكتبها أحد
        DB::table('users')->orderBy('id')->select('id', 'companies')->chunkById(500, function ($rows) {
            $all = $rows->filter(fn ($u) => array_filter(array_map('strval', array_filter((array) json_decode((string) $u->companies, true), 'is_scalar'))) === [])->pluck('id')->all();
            DB::table('users')->whereIn('id', $all)->update(['company_reach' => 'all']);
            DB::table('users')->whereIn('id', $rows->pluck('id')->diff($all)->all())->update(['company_reach' => 'listed']);
        });
    }

    /** ومن حُصر بلا شركةٍ يعود الفراغُ عنده «الكلّ»: الشيفرةُ الأقدمُ لا تعرف غيرَ ذلك، فيُوقَف حتى يُراجَع ولا يُفتح له ما لم يكن له */
    public function down(): void
    {
        DB::table('users')->where('company_reach', 'listed')->orderBy('id')->select('id', 'companies')->chunkById(500, function ($rows) {
            $none = $rows->filter(fn ($u) => array_filter((array) json_decode((string) $u->companies, true)) === [])->pluck('id')->all();
            DB::table('users')->whereIn('id', $none)->update(['status' => 'موقوف']);
        });
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn(['company_reach', 'company_reach_at', 'company_reach_by', 'company_reach_ok_at', 'company_reach_ok_by']));
    }
};
