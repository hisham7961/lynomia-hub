<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** سببُ القرار على الطلب نفسِه — كان يصل الطالبَ إشعاراً ولا يبقى على الطلب. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('approvals', 'decision_note')) return;
        Schema::table('approvals', fn (Blueprint $t) => $t->text('decision_note')->nullable());
    }

    public function down(): void
    {
        if (! Schema::hasColumn('approvals', 'decision_note')) return;
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn('decision_note'));
    }
};
