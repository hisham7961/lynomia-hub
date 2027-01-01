<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (C-050، C-051) متى طلب الموقعُ نفسُه أن نبتعد، غيرَ راحةٍ قدّرناها نحن. ولماذا تُركت أسعارُ صفحة */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('outside_hosts') && ! Schema::hasColumn('outside_hosts', 'asked_until')) Schema::table('outside_hosts', fn (Blueprint $t) => $t->timestamp('asked_until')->nullable());
        if (Schema::hasTable('page_versions') && ! Schema::hasColumn('page_versions', 'unsure_why')) Schema::table('page_versions', fn (Blueprint $t) => $t->json('unsure_why')->nullable());
    }

    public function down(): void
    {
        if (Schema::hasColumn('outside_hosts', 'asked_until')) Schema::table('outside_hosts', fn (Blueprint $t) => $t->dropColumn('asked_until'));
        if (Schema::hasColumn('page_versions', 'unsure_why')) Schema::table('page_versions', fn (Blueprint $t) => $t->dropColumn('unsure_why'));
    }
};
