<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** (E-019 وE-013) من سُئل من الموظفين الرقميين عن قرارٍ أو دُعي إلى اجتماع، والمهمّةُ التي يكتب فيها. وقولُه مسودةُ تلك المهمّة */
return new class extends Migration {
    public function up(): void
    {
        if (! Schema::hasTable('ai_voices')) Schema::create('ai_voices', function (Blueprint $t) {
            $t->uuid('id')->primary();
            $t->string('module', 40);
            $t->uuid('record_id');
            $t->uuid('company_id');
            $t->uuid('session_id');
            $t->unsignedInteger('round')->nullable();
            $t->uuid('deployment_id');
            $t->uuid('task_id')->unique('ai_voices_task_uq');
            $t->uuid('asked_by')->nullable();
            $t->timestamps();
            $t->index(['module', 'record_id'], 'ai_voices_record_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_voices');
    }
};
