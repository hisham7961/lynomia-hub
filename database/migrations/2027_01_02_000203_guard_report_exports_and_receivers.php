<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ما يُقابَل قبل أن يُقال عن ملفِّ تقريرٍ «جاهز»، وحالُ كلِّ مستلمٍ في صفِّه بدل قراءة كلِّ ما أُرسل إليه */
return new class extends Migration
{
    private const EXPORT = ['claim', 'sources', 'digest', 'bytes'];

    public function up(): void
    {
        $new = array_filter(self::EXPORT, fn (string $c) => ! Schema::hasColumn('report_exports', $c));
        if ($new !== []) {
            Schema::table('report_exports', function (Blueprint $t) use ($new) {
                if (in_array('claim', $new, true)) $t->uuid('claim')->nullable();          // رمزُ من يكتب فيه: كلُّ تحديثٍ مشروطٌ به
                if (in_array('sources', $new, true)) $t->text('sources')->nullable();      // `odoo_companies` التي كانت مربوطةً بالشركة حين طُلب
                if (in_array('digest', $new, true)) $t->string('digest', 40)->nullable();  // بصمةُ ما قُرئ: الرقمُ الأوّلُ وعددُ الصفوف وكلُّ صفّ
                if (in_array('bytes', $new, true)) $t->unsignedBigInteger('bytes')->default(0);   // حجمُ ما سُجّل مكتوباً
            });
        }
        if (! Schema::hasColumn('report_schedule_people', 'last_status')) {
            Schema::table('report_schedule_people', fn (Blueprint $t) => $t->string('last_status', 20)->nullable());   // ما جرى له في آخر دورٍ أُغلق
        }
    }

    public function down(): void
    {
        Schema::table('report_exports', fn (Blueprint $t) => $t->dropColumn(self::EXPORT));
        Schema::table('report_schedule_people', fn (Blueprint $t) => $t->dropColumn('last_status'));
    }
};
