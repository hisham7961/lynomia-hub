<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AskThread;
use App\Models\AskTurn;
use App\Models\Contract;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Brief\ExecBrief;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **النشرُ يضع الشيفرةَ، ثم نسخةً احتياطيّة، ثم الهجرة** (`.cpanel.yml`). وبينهما يعمل ما كان يعمل، وتغيب الميزةُ الجديدةُ وحدَها
 * (`DeployWithoutMigrateTest`).
 */
class AskBeforeMigrationTest extends AskReadyCase
{
    public function test_قبل_أعمدةِ_المحادثة_تُفتح_الصفحةُ_ويُجاب_السؤالُ_ولا_تُحفظ_محادثةٌ_تنسى_سجلَّها_أو_ملفَّها(): void
    {
        $steps = array_fill(0, 4, ['kind' => 'answer', 'answer' => 'هذا جوابُه QWXZ-SAID [#1].', 'sources' => [1]]);
        $this->app->bind(AskGenerator::class, fn () => new ScriptedGenerator($steps));
        $contract = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'عقد صيانة', 'company_id' => $this->alpha->id, 'status' => 'ساري']);
        $old = AskMemory::record($this->asker, null, 'سؤالٌ سابق QWXZ-OLD', ['ok' => true, 'answer' => 'جوابٌ سابق', 'sources' => []]);
        Schema::table('ask_threads', fn ($t) => $t->dropColumn(['about_module', 'about_id', 'file']));

        // SQLite تسكت عن عمودٍ غائبٍ في SELECT وMySQL ترميه، فالحكمُ على ما سُئلت عنه القاعدة
        $missing = [];
        DB::listen(function ($q) use (&$missing) {
            if (str_contains($q->sql, 'about_module')) $missing[] = $q->sql;
        });
        $this->actingAs($this->asker)->get(route('ask.index'))->assertOk()->assertSee('QWXZ-OLD');
        $this->assertSame([], $missing);

        $file = UploadedFile::fake()->createWithContent('شروط.txt', 'غرامةُ التأخير بنسبة 7.25 بالمئة.');
        foreach ([['module' => 'contracts', 'id' => (string) $contract->id], ['q' => 'ما الغرامة؟', 'file' => $file],
            ['q' => 'ما الغرامة؟', 'file' => $file, 'thread' => (string) $old->id]] as $in) {
            $this->post(route('ask.run'), $in)->assertOk()->assertSee('QWXZ-SAID');
        }
        $this->assertSame([1, 1], [AskThread::query()->count(), AskTurn::query()->count()]);
    }

    public function test_قبل_جدولي_القياس_وعمود_الموجز_يُفتح_مركزُ_الذكاء_ويُبنى_الموجز(): void
    {
        foreach (['ai_benchmark_cases', 'ai_benchmark_runs'] as $table) Schema::drop($table);
        Schema::table('exec_briefs', fn ($t) => $t->dropColumn('sections'));

        $this->actingAs($this->owner)->get(route('ai.index'))->assertOk()->assertDontSee('قياس النماذج');
        $this->get(route('ai.benchmark'))->assertNotFound();
        $this->artisan('hub:ai-benchmark')->assertSuccessful();
        ExecBrief::build($this->owner);
        $this->get(route('ai.brief'))->assertOk();
    }
}
