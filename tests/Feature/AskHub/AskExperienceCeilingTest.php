<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AiProvider;
use App\Models\Contract;
use App\Models\Employee;
use App\Models\Task;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Benchmark\Exam;
use App\Support\Ai\Privacy\Classification as C;
use App\Support\Ai\Privacy\Sensitivity;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** سقفُ المزوّد (C-013) على أبواب السؤال الجديدة: سجلٌّ مفتوح، وملفٌّ مرفق، و«ماذا ينتظرني»، والقياس */
class AskExperienceCeilingTest extends AskReadyCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(LiteLlmFixtures::answer('قرأتُه [#1].', LiteLlmFixtures::usage()), 200)]);
        $this->app->bind(AskGenerator::class, LiteLlmAskGenerator::class);
    }

    private function ceiling(?string $level): void
    {
        AiProvider::query()->orderBy('id')->firstOrFail()->forceFill(['max_classification' => $level])->save();
    }

    /** @param array<string, mixed> $in */
    private function ask(array $in): string
    {
        return (string) $this->actingAs($this->asker)->post(route('ask.run'), $in)->assertOk()->getContent();
    }

    public function test_سجلٌّ_مفتوحٌ_يُحكم_بدرجة_ما_فيه(): void
    {
        $e = Employee::create(['name' => 'موظف ألف', 'company_id' => $this->alpha->id, 'phone' => '0790001122']);
        $c = Contract::create(['title' => 'عقدُ الصيانة', 'type' => 'عقد صيانة', 'company_id' => $this->alpha->id, 'value' => 48210, 'status' => 'ساري']);

        $this->ceiling(C::CONFIDENTIAL);
        $this->assertStringContainsString(AskFailures::message(AskFailures::ABOVE_CEILING), $this->ask(['module' => 'hr', 'id' => (string) $e->id]));
        Http::assertNothingSent();
        $this->assertStringContainsString('قرأتُه', $this->ask(['module' => 'contracts', 'id' => (string) $c->id]));
        Http::assertSentCount(1);

        $this->ceiling(C::INTERNAL);
        $this->ask(['module' => 'contracts', 'id' => (string) $c->id]);
        Http::assertSentCount(1);
    }

    public function test_وقارئُه_بالسؤال_بين_قرّائه(): void
    {
        $e = Employee::create(['name' => 'موظف ألف', 'company_id' => $this->alpha->id, 'phone' => '0790001122']);
        \App\Support\Access\RecordReads::track(['hr'], 365);
        $this->ask(['module' => 'hr', 'id' => (string) $e->id]);
        $this->assertSame(1, DB::table('record_reads')->where('record_id', $e->id)->where('user_id', $this->asker->id)->count());
    }

    public function test_ملفٌّ_فيه_رقمُ_شخصٍ_لا_يخرج_تحت_سقفٍ_سري(): void
    {
        $file = fn (string $text) => ['q' => 'ما الذي فيه؟', 'file' => UploadedFile::fake()->createWithContent('ملف.txt', $text)];
        $this->ceiling(C::CONFIDENTIAL);
        $this->ask($file('هاتفُ سالم 0790001122 لمن يسأل عنه، والغرامةُ في البند الرابع من العقد.'));
        Http::assertNothingSent();
        $this->ask($file('الغرامةُ في البند الرابع من العقد، ولا شيءَ غيرُها في هذه الصفحة.'));
        Http::assertSentCount(1);

        $this->ceiling(C::INTERNAL);
        $this->ask($file('الغرامةُ في البند الرابع من العقد، ولا شيءَ غيرُها في هذه الصفحة.'));
        Http::assertSentCount(1);
    }

    public function test_ماذا_ينتظرني_يُجاب_بلا_مزوّد_ودرجتُه_من_صفوفه(): void
    {
        Task::create(['title' => 'راجع العرض', 'status' => 'جديدة', 'due' => now()->toDateString(), 'assignee_id' => $this->asker->id, 'company_id' => $this->alpha->id]);
        $this->ceiling(C::PUBLIC);
        $this->assertStringContainsString('راجع العرض', $this->ask(['q' => 'ماذا ينتظرني؟']));
        Http::assertNothingSent();

        $of = fn (array ...$rows) => Sensitivity::result(['tool' => 'hub_waiting', 'module' => null, 'rows' => $rows]);
        $this->assertSame(C::CONFIDENTIAL, $of(['what' => 'مهمة', 'module' => 'tasks', 'id' => 'x']));
        $this->assertSame(C::RESTRICTED, $of(['what' => 'مهمة', 'module' => 'tasks', 'id' => 'x'], ['what' => 'إجازة', 'module' => 'leaves', 'id' => 'y']));
    }

    /** أسئلتُه عن شركةٍ مصنوعة: يُقاس مزوّدٌ سقفُه «عام»، وإن حملت أدواتُها درجةَ السجلّات */
    public function test_القياسُ_عامٌّ_مهما_قرأت_أدواتُه(): void
    {
        $asks = \Mockery::mock(AskGenerator::class);
        $asks->shouldReceive('govern')->once()->with(\Mockery::on(fn (array $gov) => [$gov['sensitivity'], $gov['user']] === [C::PUBLIC, 'u']));
        (new Exam($asks, \App\Models\AiModel::query()->firstOrFail(), 'run', 'case', fn () => 1000))->govern(['sensitivity' => C::RESTRICTED, 'user' => 'u']);
    }
}
