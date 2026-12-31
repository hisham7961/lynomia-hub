<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-009) مهارةٌ أوقفها من يدير لكلِّ الموظفين الرقميين في شركة. و`skills` في هذا النظام شهاداتُ الناس، ولا صلةَ بينهما */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_skill_stops')) Schema::create('ai_skill_stops', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->uuid('company_id');
            $t->string('skill_key', 40);
            $t->string('why', 300);
            $t->uuid('stopped_by')->nullable();
            $t->timestamp('stopped_at')->nullable();
            $t->uuid('lifted_by')->nullable();
            $t->timestamp('lifted_at')->nullable();
            $t->string('lifted_why', 300)->nullable();
            $t->timestamps();
            $t->index(['company_id', 'lifted_at'], 'ai_skill_stops_open_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_skill_stops');
    }
};
