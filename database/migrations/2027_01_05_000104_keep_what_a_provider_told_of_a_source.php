<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **ما قاله المزوّدُ عن مصدرٍ آخرَ مرّة**: عملتُه ومنطقتُه وهل الضريبةُ في مبالغه، ما قيل منها وحدَه.
 *
 * أعمدةُ `currency` و`zone` هي ما يُقرأ به، وقد كتبها شخص. وبهذا يُعرف أيُّهما: ما قاله المزوّدُ لا يُكتب فوقه، وما كتبه
 * شخصٌ خطأً يصحّحه شخص، ولا يُقال عمّا كُتب إنّ المزوّدَ قاله.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('connect_sources', 'told')) Schema::table('connect_sources', fn (Blueprint $t) => $t->json('told')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('connect_sources', 'told')) Schema::table('connect_sources', fn (Blueprint $t) => $t->dropColumn('told'));
    }
};
