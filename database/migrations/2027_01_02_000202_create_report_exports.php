<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** ملفٌّ يُجهَّز صفحةً صفحة: صاحبُه وبصمةُ حقِّه يومَ طلبه، ويُحذف بعد يوم */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('report_exports')) return;
        Schema::create('report_exports', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('user_id')->index();
            $t->string('report_key', 40);
            $t->uuid('company_id')->nullable();
            $t->string('title', 200);
            $t->text('params');                          // سلسلةُ استعلامٍ بفترةٍ مثبَّتة
            $t->string('mark', 40);
            $t->string('status', 12)->index();           // preparing · ready · stopped
            $t->string('reason', 300)->nullable();
            $t->string('through', 40)->nullable();       // حداثةُ المصدر حين بدأ
            $t->unsignedInteger('page')->default(0);
            $t->unsignedInteger('rows')->default(0);
            $t->unsignedInteger('total')->default(0);
            $t->timestamp('held_until')->nullable();     // من يكتب فيه الآن
            $t->timestamp('expires_at')->nullable();   // بلا تصريحٍ يجدّده خادمٌ قديمُ الإعداد مع كلِّ تحديث، فيُعدّ الملفُّ منتهياً
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('report_exports');
    }
};
