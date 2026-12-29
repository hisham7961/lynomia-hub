<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * **سجلُّ تشغيل المسارات** — صفٌّ لكلِّ مرّةٍ أطلق فيها سجلٌّ مساراً: أيُّ إجراءٍ نجح وأيُّه فشل ولماذا.
 *
 * كان المحرّكُ يعدّ الناجحَ وحده (`flows.runs`)، ففشلُ الإجراء يُكتب في سجلّ الأخطاء ولا يُرى في
 * شاشة المسارات. إضافيّةٌ فقط: لا تمسّ جدولاً قائماً، وتُقلَّم بـ`retention.flow_runs_days`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flow_runs')) return;

        Schema::create('flow_runs', function (Blueprint $t) {
            $t->id();                                       // تزايديٌّ: ترتيبُ التشغيل دلاليٌّ لا قرعةُ ثانية
            $t->uuid('flow_id');
            $t->string('module', 40);
            $t->string('record_id', 64);
            $t->string('event', 60);
            $t->string('status', 10);                       // ok · partial · failed
            $t->json('steps');                              // [{type, ok, error?}]
            $t->unsignedInteger('ms')->default(0);
            $t->timestamp('created_at')->nullable();

            $t->index(['flow_id', 'id'], 'flow_runs_flow_idx');
            $t->index(['created_at'], 'flow_runs_at_idx');
        });
    }

    public function down(): void
    {
        // إضافيّةٌ فقط (CLAUDE.md) — لا هدمَ في الرجوع
    }
};
