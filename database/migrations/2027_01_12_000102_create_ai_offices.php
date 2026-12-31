<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-002) مكتبُ الموظفين الرقميين: شركةٌ ومسؤولٌ بشريّ. والموظفُ الرقميُّ بلا مكتبٍ كما كان */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_offices')) Schema::create('ai_offices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('name', 80);
            $t->string('about', 300)->nullable();
            $t->uuid('company_id')->index();
            $t->uuid('responsible_user_id')->index();
            $t->string('state', 12)->default('open');   // open | closed
            $t->uuid('created_by')->nullable();
            $t->uuid('closed_by')->nullable();
            $t->timestamp('closed_at')->nullable();
            $t->string('closed_why', 300)->nullable();
            $t->timestamps();
        });
        foreach (['ai_deployments', 'ai_holds'] as $of) {
            if (Schema::hasTable($of) && ! Schema::hasColumn($of, 'office_id')) Schema::table($of, fn (Blueprint $t) => $t->uuid('office_id')->nullable()->index($of . '_office_idx'));
        }
    }

    public function down(): void
    {
        foreach (['ai_deployments', 'ai_holds'] as $of) {
            if (Schema::hasColumn($of, 'office_id')) Schema::table($of, function (Blueprint $t) use ($of) {
                $t->dropIndex($of . '_office_idx');
                $t->dropColumn('office_id');
            });
        }
        Schema::dropIfExists('ai_offices');
    }
};
