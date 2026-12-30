<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\ColumnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **ما يُقرأ من مصدر، وكلُّ قراءةٍ وأين بلغت، وما رُدّ، وما يجوز أن يكلّفه السؤال.**
 *
 * - `connect_streams`: نوعٌ واحدٌ من مصدر: أيُقرأ، وكم مرّة، وإلى أين قُرئ كاملاً (`covers`).
 * - `connect_runs`: قراءةٌ واحدة. من يحملها يحمل إيجاراً (`lease`)، والصفحةُ والمؤشّرُ والأعدادُ معاملةٌ واحدة.
 * - `connect_run_keys`: مفاتيحُ ما جاء، حتى تنتهي القراءة: ما ليس بينها ذهب من المصدر.
 * - `connect_refused`: ما لم يُقبَل وسببُه. والقيمةُ التي لم تصلح ليست فيه.
 * - `connect_budgets` و`connect_spendings`: ما يجوز في الشهر لسؤالٍ له كلفة، يقترحه شخصٌ ويعتمده آخر؛ وما بلغته الأسئلة.
 *
 * الأعمدةُ `live_*` قيمتُها قائمةٌ ما دام الصفُّ قائماً وnull بعده: فريدٌ جزئيٌّ يعمل على المحرّكين.
 *
 * الأصل: premier-dash bcbd06372 backend/database/migrations/2027_08_06_080000 و090000، و2027_08_14_091000
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('connect_streams')) Schema::create('connect_streams', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connect_source_id');
            $t->string('dataset', 40);
            $t->boolean('is_on')->default(false);
            $t->unsignedInteger('every_minutes');
            $t->date('from_day')->nullable();               // أوّلُ يومٍ أراده شخص
            $t->unsignedSmallInteger('compare_days')->nullable();
            $t->string('state', 8)->default('never');       // never|well|partial|failing|stands
            $t->string('why', 64)->nullable();
            $t->dateTime('mark_at')->nullable();            // ما بعده جديد. لا يتقدّم إلا بقراءةٍ بلغت نهايتَها
            $t->json('cursor')->nullable();
            $t->json('covers')->nullable();
            $t->dateTime('asked_at')->nullable();
            $t->dateTime('whole_at')->nullable();
            $t->dateTime('told_at')->nullable();            // آخرُ لحظةٍ قالها المصدرُ عن صفٍّ منه
            $t->dateTime('next_at')->nullable();
            $t->dateTime('compare_at')->nullable();
            $t->dateTime('on_since')->nullable();
            $t->dateTime('late_since')->nullable();
            $t->dateTime('holes_looked_at')->nullable();
            $t->uuid('set_by')->nullable();
            $t->timestamps();
            $t->unique(['connect_source_id', 'dataset'], 'connect_streams_once');
            $t->index(['is_on', 'next_at']);
            $t->index('company_id');
        });

        if (! Schema::hasTable('connect_runs')) Schema::create('connect_runs', function (Blueprint $t) {
            $t->uuid('id')->primary();                      // uuid7: ترتيبُه ترتيبُ الزمن
            $t->uuid('company_id');
            $t->uuid('connect_source_id');
            $t->unsignedBigInteger('connect_stream_id');
            $t->uuid('connect_account_id');
            $t->string('lane', 4);                          // news|past
            $t->string('live_lane', 4)->nullable();
            $t->string('mode', 12);
            $t->date('from_day')->nullable();
            $t->date('to_day')->nullable();
            $t->dateTime('since_at')->nullable();
            $t->uuid('asked_by')->nullable();               // null = الساعة
            $t->boolean('is_believed')->default(false);     // نظر شخصٌ وقال: ما غاب غاب حقّاً
            $t->unsignedInteger('manifest_version')->nullable();
            $t->string('state', 8)->default('queued');      // queued|running|whole|partial|failed|stopped
            $t->string('why', 64)->nullable();
            $t->string('detail', 64)->nullable();
            $t->json('cursor_before')->nullable();
            $t->json('cursor')->nullable();
            $t->unsignedInteger('pages')->default(0);
            foreach (['seen', 'fresh', 'changed', 'same', 'older', 'gone', 'refused'] as $what) $t->unsignedInteger("rows_{$what}")->default(0);
            $t->unsignedInteger('told_total')->nullable();
            $t->json('told')->nullable();
            $t->unsignedInteger('slices')->default(0);
            $t->unsignedSmallInteger('tries')->default(0);
            $t->unsignedInteger('seconds')->default(0);
            $t->dateTime('due_at')->nullable();
            $t->uuid('lease')->nullable();
            $t->dateTime('lease_until')->nullable();
            $t->dateTime('began_at')->nullable();
            $t->dateTime('beat_at')->nullable();
            $t->dateTime('read_at')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->uuid('stopped_by')->nullable();
            $t->uuid('goes_on_from')->nullable();
            $t->timestamps();
            $t->unique(['connect_stream_id', 'live_lane'], 'connect_runs_one_lives');
            $t->index(['state', 'due_at']);
            $t->index(['connect_account_id', 'state']);
            $t->index(['connect_source_id', 'id']);
            $t->index(['company_id', 'id']);
        });

        if (! Schema::hasTable('connect_run_keys')) Schema::create('connect_run_keys', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connect_run_id')->index();
            $t->json('keys');
        });

        if (! Schema::hasTable('connect_refused')) Schema::create('connect_refused', function (Blueprint $t) {
            $t->id();
            $t->uuid('company_id');
            $t->uuid('connect_source_id');
            $t->uuid('connect_run_id')->nullable();
            $t->string('dataset', 40);
            $this->exact($t->string('key', 191)->nullable());
            $t->string('why', 64);
            $t->string('field', 64)->nullable();
            $t->string('given', 32)->nullable();            // كلمةٌ لم يصفها البيان، لا قيمةُ حقل
            $t->char('live_digest', 64)->nullable()->unique('connect_refused_once');
            $t->unsignedInteger('times')->default(1);
            $t->dateTime('first_at')->nullable();
            $t->dateTime('last_at')->nullable();
            $t->string('state', 8)->default('open');        // open|played|given_up
            $t->dateTime('ended_at')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->string('ended_why', 500)->nullable();
            $t->timestamps();
            $t->index(['connect_source_id', 'dataset', 'state']);
            $t->index(['company_id', 'state', 'id']);
        });

        if (! Schema::hasTable('connect_budgets')) Schema::create('connect_budgets', function (Blueprint $t) {
            $t->id();
            $this->ofAnAccount($t);
            $t->unsignedInteger('version');
            $t->decimal('amount', 12, 2);
            $t->char('currency', 3);
            $t->string('state', 8)->default('proposed');    // proposed|approved|refused|ended
            $t->string('live_state', 8)->nullable();        // proposed أو approved: واحدٌ من كلٍّ لحساب
            $t->string('why', 500);
            $t->uuid('proposed_by');
            $t->dateTime('proposed_at')->nullable();
            $t->uuid('decided_by')->nullable();             // غيرُ من اقترح
            $t->dateTime('decided_at')->nullable();
            $t->uuid('ended_by')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->timestamps();
            $t->unique(['connect_account_id', 'version'], 'connect_budgets_versions');
            $t->unique(['connect_account_id', 'live_state'], 'connect_budgets_one_of_each');
        });

        if (! Schema::hasTable('connect_spendings')) Schema::create('connect_spendings', function (Blueprint $t) {
            $t->id();
            $this->ofAnAccount($t);
            $t->date('month');                              // أوّلُ يومٍ منه، بتوقيت UTC
            $t->char('currency', 3);
            $t->unsignedInteger('questions')->default(0);
            $t->decimal('amount', 14, 6)->default(0);
            $t->timestamps();
            $t->unique(['connect_account_id', 'month', 'currency'], 'connect_spendings_once');
        });
    }

    public function down(): void
    {
        foreach (['connect_spendings', 'connect_budgets', 'connect_refused', 'connect_run_keys', 'connect_runs', 'connect_streams'] as $table) Schema::dropIfExists($table);
    }

    private function ofAnAccount(Blueprint $t): void
    {
        $t->uuid('company_id')->index();
        $t->uuid('connect_account_id');
    }

    /** رقمُ المزوّد يفرّق بين الحرف الكبير والصغير */
    private function exact(ColumnDefinition $column): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) $column->collation('utf8mb4_bin');
    }
};
