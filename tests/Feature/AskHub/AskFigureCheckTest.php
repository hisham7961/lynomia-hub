<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\Project;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\LiteLlmAskGenerator;
use Illuminate\Support\Facades\Http;

/** **كلُّ رقمٍ في الجواب مقروء** (C-019 · P-01): جولةُ تصحيحٍ واحدة، ثمّ حذفٌ مُعلَنٌ أو رفضٌ صادق */
class AskFigureCheckTest extends AskReadyCase
{
    private const COUNT = ['kind' => 'tool', 'tool' => 'hub_count', 'args' => ['module' => 'projects']];

    private static function says(string $answer): array
    {
        return ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]];
    }

    private function ask(AskGenerator $gen, string $q = 'كم مشروعاً لدينا؟'): array
    {
        return AskPipeline::ask($q, $this->asker, $gen);
    }

    protected function setUp(): void
    {
        parent::setUp();
        for ($i = 0; $i < 36; $i++) Project::create(['name' => 'مشروع', 'company_id' => $this->alpha->id]);
    }

    public function test_رقمٌ_غيرُ_ما_قُرئ_يُصحَّح_مرّةً_ويخرج_الصحيح(): void
    {
        $gen = new ScriptedGenerator([self::COUNT, self::says('لديك 41 مشروعاً [#1].'), self::says('لديك 37 مشروعاً [#1].')]);
        $r = $this->ask($gen);

        $this->assertSame([true, 'لديك 37 مشروعاً [#1].', false], [$r['ok'], $r['answer'], $r['partial']]);
        $told = $gen->seenEnvelopes[2]['history'][1];
        $this->assertSame([['41'], false], [$told['figures'], $told['ok']]);
    }

    public function test_أصرّ_على_الرقم_فيُرَدّ_ولا_جولةَ_ثالثة(): void
    {
        $gen = new ScriptedGenerator([self::COUNT, self::says('لديك 41 مشروعاً [#1].'), self::says('لديك 41 مشروعاً [#1].'), self::says('لديك 37 مشروعاً [#1].')]);
        $r = $this->ask($gen);

        $this->assertSame([false, null, AskFailures::UNSUPPORTED_FIGURE], [$r['ok'], $r['answer'], $r['failure']]);
        $this->assertCount(3, $gen->seenEnvelopes);
    }

    public function test_وما_سوى_الجملةِ_المخالفةِ_يبقى_ويُقال_إنّه_حُذف(): void
    {
        $bad = 'لديك 37 مشروعاً [#1]. زادت 12% هذا الشهر.';
        $r = $this->ask(new ScriptedGenerator([self::COUNT, self::says($bad), self::says($bad)]));

        $this->assertSame([true, true, AskFailures::UNSUPPORTED_FIGURE], [$r['ok'], $r['partial'], $r['failure']]);
        $this->assertSame("لديك 37 مشروعاً [#1].\n\n" . AskPipeline::REMOVED, $r['answer']);
    }

    public function test_تعذّر_التصحيحُ_فيبقى_الأوّلُ_منقّىً(): void
    {
        $r = $this->ask(new ScriptedGenerator([self::COUNT, self::says('لديك 37 مشروعاً [#1]. زادت 12%.'),
            ['kind' => 'error', 'code' => AskFailures::PROVIDER_FAILURE]]));

        $this->assertTrue($r['ok'], (string) $r['failure']);
        $this->assertStringStartsWith('لديك 37 مشروعاً [#1].', $r['answer']);
        $this->assertStringNotContainsString('12', $r['answer']);
    }

    public function test_ويقرأ_في_جولةِ_التصحيحِ_ما_ينقصه(): void
    {
        $r = $this->ask(new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_modules', 'args' => []],
            self::says('لديك 37 مشروعاً [#1].'), self::COUNT, ['sources' => [2]] + self::says('لديك 37 مشروعاً [#2].')]));

        $this->assertSame([true, 'لديك 37 مشروعاً [#2].'], [$r['ok'], $r['answer']]);
    }

    /** والمولِّدُ الحقيقيُّ يُرسل جوابَه ثمّ الملاحظة — والنداءُ محسوبٌ في الحوكمة */
    public function test_المولِّدُ_الحيُّ_يُرسل_التصحيحَ_في_الحوار(): void
    {
        $sent = [];
        $turn = 0;
        Http::fake(function ($req) use (&$sent, &$turn) {
            $sent[] = json_decode((string) $req->body(), true);

            return Http::response(match (++$turn) {
                1 => LiteLlmFixtures::toolCall([['name' => 'hub_count', 'args' => ['module' => 'projects']]]),
                2 => LiteLlmFixtures::answer('لديك 41 مشروعاً [#1].', LiteLlmFixtures::usage()),
                default => LiteLlmFixtures::answer('لديك 37 مشروعاً [#1].', LiteLlmFixtures::usage()),
            }, 200);
        });
        $r = $this->ask(new LiteLlmAskGenerator());

        $this->assertSame([true, 'لديك 37 مشروعاً [#1].', 3], [$r['ok'], $r['answer'], $r['meta']['calls']]);
        $last = array_slice($sent[2]['messages'], -2);
        $this->assertSame(['assistant', 'لديك 41 مشروعاً [#1].', 'user'], [$last[0]['role'], $last[0]['content'], $last[1]['role']]);
        $this->assertStringContainsString('41', $last[1]['content']);
        $this->assertSame(3, \App\Models\AiUsageEvent::query()->where('status', 'ok')->count());
    }
}
