<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * (C-013) سقفُ ما يُرسَل إلى كلِّ مزوّد، وتضييقُه على نموذجٍ بعينه. `null` = لم يُحدَّد: يستقبل كلَّ شيءٍ كما كان.
 * و`is_local` قولُ المدير إن النماذج على خادم الشركة نفسها.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['ai_providers', 'ai_models'] as $t) {
            if (! Schema::hasColumn($t, 'max_classification')) Schema::table($t, fn (Blueprint $b) => $b->string('max_classification', 16)->nullable());
        }
        if (! Schema::hasColumn('ai_providers', 'is_local')) Schema::table('ai_providers', fn (Blueprint $b) => $b->boolean('is_local')->default(false));
    }

    public function down(): void
    {
        Schema::table('ai_providers', fn (Blueprint $b) => $b->dropColumn(['max_classification', 'is_local']));
        Schema::table('ai_models', fn (Blueprint $b) => $b->dropColumn('max_classification'));
    }
};
