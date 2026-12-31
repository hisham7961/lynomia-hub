<?php

use App\Support\Platform\Approvals\HeldSecrets;
use Illuminate\Database\Migrations\Migration;

/** أسرارٌ حُفظت بنصّها في طلبات الموافقة وفي نسخها. وما في التدقيق منها يسمّيه `hub:encrypt-vault` لتُبدَّل */
return new class extends Migration
{
    public function up(): void
    {
        HeldSecrets::sealKept();
    }

    /** المشفَّرُ يقرؤه ما قبل هذا الإصدار كما يقرؤه هذا: لا شيءَ يُعاد */
    public function down(): void {}
};
