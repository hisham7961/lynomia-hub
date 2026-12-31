<?php

namespace Tests\Feature\Review24;

use App\Contracts\AskGenerator;
use App\Models\AskThread;
use App\Models\Contract;
use App\Models\Task;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskOpening;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Http\UploadedFile;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\ScriptedGenerator;

class FileAndWaitingTest extends AskReadyCase
{
    private function says(string $text, array $sources = []): ScriptedGenerator
    {
        $gen = new ScriptedGenerator([['kind' => 'answer', 'answer' => $text, 'sources' => $sources]]);
        $this->app->instance(AskGenerator::class, $gen);

        return $gen;
    }

    public function test_ملفٌّ_أُرفق_والمساعدُ_مطفأٌ_لا_تُحفظ_محادثتُه_بلا_ملفّها(): void
    {
        Settings::put('ai.enabled', '0', 'test');
        FeatureRegistry::flush();
        $this->says('x');
        $f = UploadedFile::fake()->createWithContent('عقد.txt', 'الغرامةُ في البند الرابع QWXZ.');
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'كم الغرامة؟', 'file' => $f]);
        $this->assertSame(0, AskThread::query()->count(), 'محادثةٌ بلا ملفِّها تُسأل متابعتُها بلا ملفّ');
    }

    public function test_سجلٌّ_مفتوحٌ_يُمرّر_قولَ_لا_توجد_مهامُّ_ولم_تُقرأ_المهام(): void
    {
        Task::create(['title' => 'متأخرة', 'status' => 'جديدة', 'due' => now()->subDays(9)->toDateString(), 'company_id' => $this->alpha->id]);
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'عقد صيانة', 'company_id' => $this->alpha->id, 'status' => 'ساري']);
        $bare = AskPipeline::ask('أعندنا مهامُّ متأخرةٌ في الشركة؟', $this->asker, $this->says('لا توجد مهامُّ متأخرة.'));
        $this->assertFalse($bare['ok']);
        $this->says('لا توجد مهامُّ متأخرة.');
        $r = AskOpening::of($this->asker, ['q' => 'أعندنا مهامُّ متأخرةٌ في الشركة؟', 'module' => 'contracts', 'id' => (string) $c->id])->ask($this->asker);
        $this->assertFalse($r['ok'] && ! str_contains((string) $r['answer'], 'لم يُقرأ'), (string) $r['answer']);
    }
}
