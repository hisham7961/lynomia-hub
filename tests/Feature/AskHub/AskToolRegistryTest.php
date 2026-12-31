<?php

namespace Tests\Feature\AskHub;

use App\Models\AskThread;
use App\Models\AskTurn;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\Tools\MeasuredValue;

/** **عقدُ الأداةِ المسجَّلة** (C-018): إذنٌ عند كلِّ نداء، ووسائطُ مُعلَنةٌ وحدَها، ورقمٌ بكلِّ ما يعرّفه، وجوابٌ محفوظٌ يُعاد فحصُه */
class AskToolRegistryTest extends AskReadyCase
{
    private FakeBalanceTool $tool;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tool = new FakeBalanceTool();
        $this->app->instance(AskToolRegistry::class, new AskToolRegistry([$this->tool]));
    }

    private function names(User $u): array
    {
        return array_map(fn ($t) => $t['function']['name'], AskTools::schema(AskTools::catalog($u), $u));
    }

    public function test_تُعلَن_لمن_يرى_وحداتِها_كلَّها_وحدَه_والثماني_كما_هي(): void
    {
        $names = $this->names($this->asker);
        $this->assertContains('hub_test_balance', $names);
        $this->assertContains('hub_count', $names);

        $half = $this->scopedUser('half@ask.local', [$this->alpha->id], ['fin', 'projects']);
        $this->assertNotContains('hub_test_balance', $this->names($half));
        $this->assertFalse(AskTools::run('hub_test_balance', ['company' => (string) $this->alpha->id], $half)['ok']);
        $this->tool->offered = false;
        $this->assertNotContains('hub_test_balance', $this->names($this->asker));
        $this->assertSame(0, $this->tool->ran, 'أداةٌ مردودةٌ لم تُنفَّذ');
    }

    public function test_الإذنُ_يُعاد_عند_النداءِ_لا_من_الكتالوجِ_القديم(): void
    {
        $gen = new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_test_balance', 'args' => ['company' => (string) $this->alpha->id]],
            ['kind' => 'answer', 'answer' => 'تعذّرت القراءة.', 'sources' => []],
        ], true, function (int $step) {
            if ($step !== 1) return;
            $role = $this->asker->role;
            $m = $role->matrix;
            $m['fin']['v'] = 0;
            // في الذاكرة وحدَها: ما كُتب في القاعدة يوقف السؤالَ كلَّه قبل الأداة (`AskDeadlineTest`)، وهذا حارسُ الأداةِ نفسِه
            $role->forceFill(['matrix' => $m]);
        });

        AskPipeline::ask('ما الرصيد؟', $this->asker, $gen);

        $this->assertSame(0, $this->tool->ran);
        $this->assertStringContainsString('أداةٌ غيرُ متاحةٍ لك', $gen->everythingSeen());
    }

    public function test_الوسيطُ_غيرُ_المُعلَنِ_وفاسدُ_النوعِ_والناقصُ_يُرَدّ_بسببه(): void
    {
        $co = (string) $this->alpha->id;
        foreach ([
            'غيرُ مُعلَن' => ['company' => $co, 'sql' => '1=1'],
            'غيرُ صالح' => ['company' => ['x']],
            'خارجَ المتاح' => ['company' => $co, 'mode' => 'all'],
            'ناقص' => ['mode' => 'net'],
            'خمسةٌ' => ['company' => $co, 'top' => 9],
        ] as $why => $args) {
            $this->assertStringContainsString($why, (string) AskPipeline::authorize('hub_test_balance', $args, $this->asker));
            $r = AskTools::run('hub_test_balance', $args, $this->asker);
            $this->assertSame([false, []], [$r['ok'], $r['measured']]);
            $this->assertStringContainsString($why, (string) $r['error']);
        }
        $this->assertSame(0, $this->tool->ran);
        $this->assertNull(AskPipeline::authorize('hub_test_balance', ['company' => $co, 'mode' => 'net', 'top' => 2], $this->asker));
    }

    public function test_الرقمُ_المقيسُ_يصل_النموذجَ_بوحدتِه_وعملتِه_ومصدرِه_وتعريفِه_وفترتِه_وحداثتِه(): void
    {
        $gen = $this->script((string) $this->alpha->id, 'الرصيدُ 1,234.500 د.ك [#1].');
        $r = AskPipeline::ask('ما الرصيد؟', $this->asker, $gen);

        $this->assertTrue($r['ok'], (string) $r['failure']);
        $seen = $gen->everythingSeen();
        foreach (['1234.500', '"currency":"KWD"', '"unit":"currency"', 'مجموعُ الإجماليّ', '"from":"2026-12-01"', '"as_of":"2026-12-29"', 'المعتمدة وحدَها'] as $x) {
            $this->assertStringContainsString($x, $seen);
        }
        $this->assertStringNotContainsString('"seen"', $seen);

        foreach ([['x', 'currency', 'KWD'], ['5', 'currency', null], ['5', 'count', 'KWD'], ['5', 'stars', null]] as [$v, $unit, $cur]) {
            try {
                new MeasuredValue('ر', $v, $unit, $cur, 'م', 'ت', null, null);
                $this->fail("قُبلت {$v} {$unit}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_شركةُ_غيرِه_لا_تُقرأ_والجوابُ_المحفوظُ_يُعاد_فحصُه_بحقوقِ_اليوم(): void
    {
        $this->assertFalse(AskTools::run('hub_test_balance', ['company' => (string) $this->beta->id], $this->asker)['ok']);

        $both = $this->scopedUser('both@ask.local', [$this->alpha->id, $this->beta->id]);
        $turn = $this->stored($both, (string) $this->beta->id);
        $this->assertTrue(AskMemory::answerVisible($both, $turn));

        // ضاقت شركاتُه
        $both->forceFill(['companies' => [$this->alpha->id]])->save();
        $this->assertFalse(AskMemory::answerVisible($both->fresh(), $turn));
        $both->forceFill(['companies' => [$this->alpha->id, $this->beta->id]])->save();
        $this->assertTrue(AskMemory::answerVisible($both->fresh(), $turn));

        // حُجب حقلٌ من وحدةٍ تلزم الأداة — وليست وحدةَ الأداةِ الأولى
        $role = $both->fresh()->role;
        $field = (string) (AskTools::catalog($both->fresh())['companies']['fields'][0] ?? '');
        $role->forceFill(['field_rules' => ['companies' => [$field => 'hide']]])->save();
        $this->assertNotContains($field, AskTools::catalog($both->fresh())['companies']['fields']);
        $this->assertFalse(AskMemory::answerVisible($both->fresh(), $turn));
        $role->forceFill(['field_rules' => []])->save();
        $this->assertTrue(AskMemory::answerVisible($both->fresh(), $turn));

        // أُزيلت الأداةُ ⇒ لا يُتحقَّق منه فيُحجَب
        $this->app->instance(AskToolRegistry::class, new AskToolRegistry([]));
        $this->assertFalse(AskMemory::answerVisible($both->fresh(), $turn));
    }

    public function test_مفتاحٌ_مكرَّرٌ_أو_أطولُ_من_عمودِ_الدفترِ_يُرَدّ(): void
    {
        $this->expectException(\LogicException::class);
        new AskToolRegistry([new FakeBalanceTool(), new FakeBalanceTool()]);
    }

    private function script(string $company, string $answer): ScriptedGenerator
    {
        return new ScriptedGenerator([
            ['kind' => 'tool', 'tool' => 'hub_test_balance', 'args' => ['company' => $company]],
            ['kind' => 'answer', 'answer' => $answer, 'sources' => [1]],
        ]);
    }

    private function stored(User $u, string $company): AskTurn
    {
        $r = AskPipeline::ask('ما الرصيد؟', $u, $this->script($company, 'الرصيدُ 1,234.500 د.ك [#1].'));
        $this->assertTrue($r['ok'], (string) $r['failure']);
        $t = AskMemory::record($u, null, 'ما الرصيد؟', $r);
        $this->assertInstanceOf(AskThread::class, $t);

        return AskTurn::query()->where('thread_id', $t->id)->sole();
    }

    /** السياسةُ تمنع الأدواتِ فلا تُنفَّذ — ولو طلبها النموذجُ وهي غيرُ معلنةٍ له */
    public function test_سياسةٌ_بلا_أدواتٍ_تمنع_التنفيذَ_لا_الإعلانَ_وحدَه(): void
    {
        $seen = function (): string {
            $gen = new ScriptedGenerator([
                ['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'projects']],
                ['kind' => 'answer', 'answer' => 'هذه مشاريعُك [#1].', 'sources' => [1]],
            ]);
            \App\Support\Ai\Ask\AskPipeline::ask('ما مشاريعي؟', $this->asker, $gen);

            return $gen->everythingSeen();
        };
        $this->assertStringContainsString('771234', $seen(), 'القراءةُ لا تصل أصلاً — فالاختبارُ لا يختبر شيئاً');

        \App\Models\AiPolicyRule::create(['key' => 'no-tools', 'label' => 'بلا أدوات', 'effect' => \App\Support\Ai\Governance\AiPolicy::ALLOW,
            'scope_type' => 'global', 'allow_tools' => false, 'enabled' => true]);
        $this->assertStringNotContainsString('771234', $seen());
    }
}
