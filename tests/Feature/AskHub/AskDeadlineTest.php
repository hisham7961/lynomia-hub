<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AiProvider;
use App\Models\AiUsageEvent;
use App\Models\Company;
use App\Models\Project;
use App\Support\Access\CompanyGrants;
use App\Support\Ai\Ask\AskAudit;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use App\Support\Ai\Routing\AiRouting;
use App\Support\Platform\Settings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** مهلةُ السؤال كلِّه، وحقُّ صاحبه قبل كلِّ دورة، ومعرّفُه الواحد من البابين (C-016 وC-017) */
class AskDeadlineTest extends AskReadyCase
{
    use InteractsWithMobileAuth;

    private const LIST = ['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'projects']];

    private const SAID = ['kind' => 'answer', 'answer' => 'لديك «مشروعُ ألِف» [#1].', 'sources' => [1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        Settings::put('ask.deadline_seconds', '60', 'test');
    }

    private function scripted(\Closure $onStep): array
    {
        $gen = new ScriptedGenerator([self::LIST, self::SAID], onStep: $onStep);

        return [AskPipeline::ask('ما مشاريعي؟', $this->asker, $gen), $gen];
    }

    public function test_لا_تبدأ_دورةٌ_لا_يكفيها_ما_بقي(): void
    {
        [$r, $gen] = $this->scripted(fn (int $n) => $n === 1 ? $this->travel(50)->seconds() : null);

        $this->assertSame(AskFailures::TIMEOUT, $r['failure'], 'الدورةُ الأولى أخذت خمسين، والباقي عشر');
        $this->assertCount(1, $gen->seenEnvelopes, 'بدأت دورةٌ لا تكفيها المهلة');
        $this->assertStringContainsString('المهلة', $r['message']);
    }

    public function test_ومن_في_مهلته_يُجاب(): void
    {
        [$r, $gen] = $this->scripted(fn () => $this->travel(20)->seconds());

        $this->assertTrue($r['ok'], (string) $r['failure']);
        $this->assertCount(2, $gen->seenEnvelopes);
    }

    public function test_حقٌّ_سُحب_بين_دورتين_يوقف_السؤال_ولا_يصل_ما_قُرئ(): void
    {
        foreach ([1, 2] as $when) {
            $role = $this->asker->role;
            $matrix = $role->matrix;
            [$r, $gen] = $this->scripted(fn (int $n) => $n === $when ? DB::table('roles')->where('id', $role->id)->update(['matrix' => '{}']) : null);

            $this->assertSame(AskFailures::RIGHTS_CHANGED, $r['failure'], "سُحب في الدورة {$when}");
            $this->assertNull($r['answer']);
            $this->assertCount($when, $gen->seenEnvelopes);
            DB::table('roles')->where('id', $role->id)->update(['matrix' => json_encode($matrix)]);
        }
    }

    public function test_وشركةٌ_سُحبت_أو_حسابٌ_أُوقف_كذلك(): void
    {
        foreach ([['companies' => json_encode([$this->beta->id])], ['status' => 'موقوف']] as $change) {
            $was = DB::table('users')->where('id', $this->asker->id)->first(array_keys($change));
            [$r] = $this->scripted(fn (int $n) => $n === 2 ? DB::table('users')->where('id', $this->asker->id)->update($change) : null);
            $this->assertSame(AskFailures::RIGHTS_CHANGED, $r['failure'], (string) json_encode($change));
            DB::table('users')->where('id', $this->asker->id)->update((array) $was);
        }
        CompanyGrants::forget();
        [$r] = $this->scripted(fn () => DB::table('users')->where('id', $this->asker->id)->update(['last_login_at' => now(), 'updated_at' => now()]));
        $this->assertTrue($r['ok'], 'ما ليس حقّاً لا يوقف سؤالاً');
    }

    /** نطاقُه مشاريعُه، والمهمّةُ له بإسنادها وحدَه: تُنقل عنه والنموذجُ يكتب، ودورُه وشركاتُه كما هي */
    public function test_ومهمّةٌ_نُقلت_عنه_بين_دورتين_كذلك(): void
    {
        $this->asker->role->forceFill(['scope' => 'proj'])->save();
        $task = (string) \Illuminate\Support\Str::uuid();
        DB::table('tasks')->insert(['id' => $task, 'title' => 'تجهيزُ العقد', 'status' => 'جديدة', 'company_id' => $this->alpha->id, 'project_id' => \App\Models\Project::query()->where('company_id', $this->alpha->id)->value('id'),
            'assignee_id' => $this->asker->id, 'created_at' => now(), 'updated_at' => now()]);
        $ask = fn (?\Closure $do) => AskPipeline::ask('صِف لي العمل المسجّل', $this->asker->fresh(), new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'tasks']],
            ['kind' => 'answer', 'answer' => 'عليك «تجهيزُ العقد» [#1].', 'sources' => [1]]], onStep: $do));
        $this->assertTrue($ask(null)['ok']);
        $r = $ask(fn (int $n) => $n === 2 ? DB::table('tasks')->where('id', $task)->update(['assignee_id' => null]) : null);
        $this->assertSame([AskFailures::RIGHTS_CHANGED, null, []], [$r['failure'], $r['answer'], $r['blocks']]);
    }

    // ── النداءُ الحقيقيّ شكلاً (بوّابةٌ مزيَّفة) ──

    private function gateway(int $seconds, array &$timeouts): void
    {
        Http::fake(function ($request, array $options) use ($seconds, &$timeouts) {
            $timeouts[] = $options['timeout'];
            $this->travel($seconds)->seconds();
            $first = ! str_contains((string) $request->body(), 'tool_call_id');

            return Http::response($first
                ? LiteLlmFixtures::toolCall([['name' => 'hub_list', 'args' => ['module' => 'projects']]])
                : LiteLlmFixtures::answer('لديك «مشروعُ ألِف» [#1].', LiteLlmFixtures::usage()));
        });
    }

    public function test_مهلةُ_النداء_تُقصّ_إلى_ما_بقي(): void
    {
        Settings::put('ai.timeout_read', '50', 'test');
        $timeouts = [];
        $this->gateway(25, $timeouts);
        $r = AskPipeline::ask('ما مشاريعي؟', $this->asker, new LiteLlmAskGenerator());

        $this->assertTrue($r['ok'], (string) $r['failure']);
        $this->assertSame([50, 35], $timeouts);
    }

    public function test_ومهلةٌ_قصصناها_لا_تُعدّ_على_المزوّد(): void
    {
        Settings::put('ask.deadline_seconds', '20', 'test');
        Http::fake(function () {
            $this->travel(20)->seconds();
            throw new ConnectionException('cURL error 28: Operation timed out after 20001 milliseconds');
        });
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(AskFailures::TIMEOUT, AskPipeline::ask('ما مشاريعي؟', $this->asker, new LiteLlmAskGenerator())['failure']);
        }
        $this->assertFalse(AiRouting::inCooldown((string) AiProvider::query()->orderBy('id')->value('id')));
        $this->assertSame(3, AiUsageEvent::query()->count(), 'كلُّ نداءٍ وقع له صفّ، ولا إعادةَ بعد نفاد المهلة');
    }

    public function test_سؤالٌ_من_الويب_وآخرُ_من_الجوال_لكلٍّ_أثرٌ_ودفترٌ_بمعرّفه(): void
    {
        $id = (string) Project::query()->where('company_id', $this->alpha->id)->value('id');
        $this->app->bind(AskGenerator::class, LiteLlmAskGenerator::class);
        Http::fake(fn () => Http::response(LiteLlmFixtures::answer('هذا «مشروعُ ألِف» [#1].', LiteLlmFixtures::usage())));

        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'ما هذا المشروع؟', 'module' => 'projects', 'id' => $id])->assertOk();
        $web = $this->pair();

        $token = $this->mobileLogin($this->asker)['access_token'];
        $said = $this->postJson('/api/mobile/v1/ask', ['q' => 'ما هذا المشروع؟', 'module' => 'projects', 'id' => $id], $this->bearer($token))
            ->assertOk()->assertJsonPath('data.ok', true)->json('data.request');
        $both = $this->pair();
        $this->assertCount(2, $both);
        $this->assertCount(1, $web);
        $this->assertContains($said, $both, 'والمعرّفُ الذي يعرضه الجوالُ هو هو');
    }

    /** معرّفاتُ الأثر، بعد التأكّد أنّ لكلٍّ منها صفّاً واحداً في الدفتر ولا صفَّ لغيرها @return list<string> */
    private function pair(): array
    {
        $audit = DB::table('audits')->where('action', AskAudit::ACTION_ASKED)->pluck('after')
            ->map(fn ($a) => (string) json_decode((string) $a, true)['correlation'])->sort()->values()->all();
        $this->assertSame($audit, AiUsageEvent::query()->pluck('correlation')->map(fn ($c) => (string) $c)->sort()->values()->all());

        return $audit;
    }
}
