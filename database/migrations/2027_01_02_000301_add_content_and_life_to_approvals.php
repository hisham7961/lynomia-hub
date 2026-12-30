<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * الأصل: premier-dash bcbd06372 backend/database/migrations (approvals.approval_requests وevents) — محمولاً على `approvals` القائم.
 *
 * كلُّ عمودٍ هنا `nullable`: الطلباتُ التي سبقت الهجرة تبقى بلا بصمةٍ ولا موعد، فيُعامَل كلٌّ منها كما كان.
 */
return new class extends Migration
{
    private const COLUMNS = ['payload_digest', 'decided_digest', 'expires_at', 'closed_at', 'closed_by', 'closed_as', 'closed_note', 'superseded_by'];

    public function up(): void
    {
        if (! Schema::hasColumn('approvals', 'payload_digest')) {
            Schema::table('approvals', function (Blueprint $t) {
                $t->char('payload_digest', 64)->nullable();     // بصمةُ المحتوى كما قُدّم
                $t->char('decided_digest', 64)->nullable();     // وكما كان ساعةَ حُسم
                $t->timestamp('expires_at')->nullable();
                $t->timestamp('closed_at')->nullable();         // أُغلق بلا قرار: لا يُكتب في decided_at فلا يُعدّ حسماً
                $t->uuid('closed_by')->nullable();
                $t->string('closed_as', 12)->nullable();        // withdrawn · superseded · expired
                $t->text('closed_note')->nullable();
                $t->uuid('superseded_by')->nullable();
                $t->index(['status', 'expires_at'], 'approvals_open_expiry_idx');
                $t->index(['record_id', 'mod'], 'approvals_target_idx');      // المعلّقُ على السجل نفسه
            });
        }

        if (! Schema::hasTable('approval_events')) {
            Schema::create('approval_events', function (Blueprint $t) {
                $t->bigIncrements('id');                        // ترتيبُ الوقوع منه، لا من ثانيةٍ تتساوى
                $t->uuid('approval_id');
                $t->string('action', 12);
                $t->uuid('actor_id')->nullable();
                $t->string('from_status', 30)->nullable();
                $t->string('to_status', 30)->nullable();
                $t->char('digest', 64)->nullable();
                $t->char('seen_digest', 64)->nullable();
                $t->unsignedSmallInteger('step')->nullable();
                $t->string('reason', 40)->nullable();
                $t->text('note')->nullable();
                $t->string('surface', 12)->nullable();
                $t->timestamp('created_at')->useCurrent();
                $t->index(['approval_id', 'id'], 'approval_events_approval_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_events');
        if (! Schema::hasColumn('approvals', 'payload_digest')) return;
        Schema::table('approvals', function (Blueprint $t) {
            $t->dropIndex('approvals_open_expiry_idx');
            $t->dropIndex('approvals_target_idx');
        });
        Schema::table('approvals', fn (Blueprint $t) => $t->dropColumn(self::COLUMNS));
    }
};
