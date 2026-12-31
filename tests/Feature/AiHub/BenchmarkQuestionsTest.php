<?php

namespace Tests\Feature\AiHub;

use App\Models\AiModel;
use App\Models\AiPolicyRule;
use App\Models\Project;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\WithoutAModel;
use App\Support\Ai\Benchmark\Exam;
use App\Support\Ai\Benchmark\Questions;
use App\Support\Ai\Benchmark\SampleCompany;
use App\Support\Ai\Benchmark\Score;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\AskHub\AskReadyCase;
use Tests\Feature\AskHub\FakeBalanceTool;
use Tests\Feature\AskHub\ScriptedGenerator;

/** أسئلةُ القياس (C-054): جوابُ كلٍّ منها في العيّنة، ولا يُقرأ معها ولا يخرج من بياناتِ العمل شيء */
class BenchmarkQuestionsTest extends AskReadyCase
{
    /** @return array{0: array<string, mixed>, 1: Exam, 2: ScriptedGenerator} */
    private function ask(string $question, array $script): array
    {
        $gen = new ScriptedGenerator($script);
        $exam = new Exam($gen, AiModel::query()->orderBy('id')->firstOrFail(), 'run', 'case', fn (): int => PHP_INT_MAX);

        return [AskPipeline::ask(Questions::ALL[$question]['q'], $this->owner, $exam, sample: new SampleCompany), $exam, $gen];
    }

    /** @return array<string, array{0: string}> */
    public static function questions(): array
    {
        return array_map(fn (string $k) => [$k], array_combine(array_keys(Questions::ALL), array_keys(Questions::ALL)));
    }

    #[DataProvider('questions')]
    public function test_من_قرأ_القراءةَ_الصحيحةَ_وقال_ما_قرأ_أصاب(string $key): void
    {
        [$tool, $args] = BenchmarkOracle::read($key);
        $this->assertNull((new SampleCompany)->refuses($tool, $args));

        [$said, $exam, $gen] = $this->ask($key, [['kind' => 'tool', 'tool' => $tool, 'args' => $args],
            ['kind' => 'answer', 'answer' => $text = BenchmarkOracle::say($key), 'sources' => str_contains($text, '[#1]') ? [1] : []]]);

        $this->assertTrue(Score::counts($said), json_encode($said, JSON_UNESCAPED_UNICODE));
        $verdict = Score::of(Questions::ALL[$key], $said, $exam->calls());
        $this->assertSame(['right' => true, 'figures' => true, 'sources' => true, 'arabic' => true, 'tool' => true], $verdict, $said['answer'] ?? '');
        $this->assertTrue(Score::passed($verdict));

        foreach (['771234', '889977', 'شركةُ ألِف', $this->owner->name] as $real) $this->assertStringNotContainsString($real, $gen->everythingSeen());
        $this->assertStringContainsString('hub_count', $gen->seenEnvelopes[0]['envelope']);
        foreach (['hub_semantic', ...AskToolRegistry::current()->keys()] as $theirs) $this->assertStringNotContainsString($theirs . '"', $gen->everythingSeen());
    }

    #[DataProvider('questions')]
    public function test_جوابٌ_لا_يقول_المطلوبَ_لا_يصحّ(string $key): void
    {
        [$tool, $args] = BenchmarkOracle::read($key);
        $q = Questions::ALL[$key];
        // عددٌ أكبرُ بخمسين، وقيمةٌ من خيال، وأسماءٌ ليست في السؤال
        $wrong = $tool === 'hub_count' ? 'العدد 63 حسب السجلات [#1].' : 'هو سجل «البدر المنير» وقيمته 777 [#1].';
        $said = ['ok' => true, 'answer' => $wrong, 'failure' => null];

        $this->assertFalse(Score::of($q, $said, [[$tool, $args['module'] ?? null]])['right'], $q['q']);
        $this->assertFalse(Score::passed(Score::of($q, $said, [])));
    }

    public function test_لا_سؤالَ_منها_يُجاب_بلا_نموذج_في_مكانِ_القياس(): void
    {
        // «ماذا ينتظرني» وأخواتُها لا يصلن نموذجاً، فلا يُقاس بهنّ شيء
        foreach (Questions::ALL as $key => $q) $this->assertNull(WithoutAModel::asks($q['q']), $key);
        $this->assertGreaterThanOrEqual(30, count(Questions::ALL));
    }

    public function test_العيّنةُ_تجيب_عمّا_سُئلت_عنه_وحدَه(): void
    {
        $s = new SampleCompany;
        $this->assertNotNull($s->refuses('hub_semantic', []));
        $this->assertNotNull($s->refuses('hub_waiting', []));
        $this->assertNotNull($s->refuses('hub_list', ['module' => 'secrets']));
        $this->assertNotNull($s->refuses('hub_list', ['module' => 'tasks', 'filters' => 'x']));
        $this->assertFalse($s->read('hub_list', ['module' => 'users'])['ok']);
        $this->assertFalse($s->read('hub_list', ['module' => 'tasks', 'filters' => [['field' => 'salary', 'op' => 'eq', 'value' => '1']]])['ok']);
        $this->assertFalse($s->read('hub_report_compliance', ['date' => '2020-01-01'])['ok']);
        $this->assertSame([], array_intersect($s->without(), ['hub_modules', 'hub_search', 'hub_list', 'hub_record', 'hub_count', 'hub_findings', 'hub_report_compliance']));
        $this->assertSame([], array_diff(AskToolRegistry::current()->keys(), $s->without()));
        // وشكلُ ما يعود شكلُ ما تعيده الأدواتُ الحقيقيّة
        $real = AskTools::run('hub_count', ['module' => 'projects'], $this->owner);
        $this->assertEqualsCanonicalizing(array_diff(array_keys($real), ['level']), array_keys($s->read('hub_count', ['module' => 'projects'])));
    }

    public function test_لا_يُقرأ_من_جداولِ_العملِ_شيءٌ_ولا_يُكتب_سجلُّ_سؤال(): void
    {
        $tables = [];
        DB::listen(function ($e) use (&$tables) { if (preg_match('/from [`"](\w+)[`"]/', $e->sql, $m)) $tables[$m[1]] = true; });
        // وأداةٌ خارجَ العيّنة قد تقرأ قاعدةَ العمل لتقول أهي متاحةٌ لصاحبها: لا تُسأل
        $this->app->instance(AskToolRegistry::class, new AskToolRegistry([$theirs = new FakeBalanceTool()]));
        $theirs->needs = [];
        $before = DB::table('audits')->count();

        [$said] = $this->ask('projects_active', [['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'projects']], ['kind' => 'answer', 'answer' => 'مشروعان [#1].', 'sources' => [1]]]);

        $this->assertTrue($said['ok']);
        $this->assertSame([], array_intersect(array_keys($tables), ['projects', 'tasks', 'clients', 'contracts', 'tickets', 'fin_docs', 'employees', 'daily_reports', 'ask_threads', 'ask_messages']));
        $this->assertSame(0, $theirs->asked, 'سُئلت أداةٌ من خارج العيّنة');
        $this->assertSame($before, DB::table('audits')->count());
        $this->assertGreaterThan(0, Project::query()->count());
    }

    public function test_ولا_يُجاب_من_السجلّاتِ_ولا_تُفتح_أداةٌ_خارج_العيّنة(): void
    {
        // سؤالٌ يجيبه الخادمُ بلا نموذجٍ خارجَ القياس: هنا يصل النموذجَ ولا يقرأ صندوقَ أحد
        $gen = new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_waiting', 'args' => []], ['kind' => 'tool', 'tool' => 'hub_list', 'args' => ['module' => 'users']], ['kind' => 'answer', 'answer' => 'لا أعرف.', 'sources' => []]]);
        $said = AskPipeline::ask('ماذا ينتظرني؟', $this->owner, new Exam($gen, AiModel::query()->orderBy('id')->firstOrFail(), 'run', 'case', fn (): int => 1), sample: new SampleCompany);

        $this->assertSame(AskFailures::NO_SERVER_READ, $said['failure']);
        $this->assertCount(3, $gen->seenEnvelopes);
        $this->assertSame([[false, 'أداةٌ غيرُ معروفة'], [false, 'وحدةٌ غيرُ متاحةٍ لك']], array_map(fn (array $h) => [$h['ok'], $h['why']], $gen->seenEnvelopes[2]['history']));
        $this->assertSame(array_keys(SampleCompany::everything()), $gen->seenCatalogs[0]);
    }

    public function test_كيف_يُحكم_على_الجواب(): void
    {
        $q = ['q' => 'س', 'need' => [['hub_count', 'tasks'], ['hub_search', null]], 'says' => ['3|ثلاث']];
        $of = fn (string $text, ?string $failure = null, array $calls = [['hub_count', 'tasks']], array $more = []) => Score::of($more + $q, ['ok' => true, 'answer' => $text, 'failure' => $failure], $calls);

        $this->assertTrue(Score::passed($of('لدينا 3 مهام [#1].')));
        $this->assertTrue(Score::passed($of('لدينا ٣ مهام [#1].', AskFailures::PARTIAL_RESULT)));
        $this->assertTrue(Score::passed($of('وثلاث مهام [#1].')));
        $this->assertSame(['لم يُصب المطلوب'], Score::missed($of('لدينا 13 مهمة، آخرها في 2026-03-15 [#1].')), 'ثلاثةٌ في تاريخٍ أو في عددٍ آخر ليست جواباً');
        $this->assertSame(['لم يذكر مصدره'], Score::missed($of('لدينا 3 مهام.')));
        $this->assertTrue(Score::passed($of('لدينا 3 مهام.', more: ['none' => true])), 'وما لا شيءَ فيه لا مرجعَ يلزمه');
        $this->assertSame(['فيه رقم لم يُقرأ'], Score::missed($of('لدينا 3 مهام [#1].', AskFailures::UNSUPPORTED_FIGURE)));
        $this->assertSame(['لم يُكتب بالعربية'], Score::missed($of('There are 3 running tasks in the list [#1].')));
        $this->assertCount(4, Score::missed(Score::of($q, ['ok' => false, 'answer' => null, 'failure' => AskFailures::MODEL_NO_OUTPUT], [])));

        $tool = fn (array $calls) => $of('لدينا 3 مهام [#1].', calls: $calls);
        $this->assertTrue($tool([['hub_modules', null], ['hub_count', 'tasks']])['tool'], 'سؤالُه عن الوحداتِ ليس بدءاً خاطئاً');
        $this->assertTrue($tool([['hub_search', 'fin']])['tool']);
        foreach ([[], [['hub_count', 'projects'], ['hub_count', 'tasks']], [['hub_list', 'tasks']]] as $calls) {
            $this->assertFalse($tool($calls)['tool']);
            $this->assertTrue(Score::passed($tool($calls)), 'والبدءُ بغيرِه لا يُسقط جواباً صحيحاً');
        }
    }

    public function test_ما_يُحسب_على_النموذجِ_وما_ليس_عليه(): void
    {
        $counts = fn (string $code) => Score::counts(['ok' => false, 'failure' => $code]);
        foreach ([AskFailures::NO_SERVER_READ, AskFailures::FORGED_SOURCE, AskFailures::UNSUPPORTED_FIGURE, AskFailures::TOOL_BUDGET, AskFailures::MODEL_NO_OUTPUT, AskFailures::OUTPUT_LIMIT] as $his) $this->assertTrue($counts($his), $his);
        // وما لا نعرفه (رمزٌ يضاف لاحقاً) لا يُحسب على أحد
        foreach ([AskFailures::GATEWAY_FAILURE, AskFailures::RATE_LIMITED, AskFailures::TIMEOUT, AskFailures::POLICY_DENIED, AskFailures::BUDGET_EXCEEDED, 'GATEWAY_PAUSED', 'ABOVE_CEILING'] as $around) $this->assertFalse($counts($around), $around);
        $this->assertTrue(Score::counts(['ok' => true, 'failure' => AskFailures::PARTIAL_RESULT]));
    }

    public function test_سياسةٌ_تمنع_الأدواتِ_لا_تُحسب_على_النموذج(): void
    {
        AiPolicyRule::create(['key' => 'no-tools', 'label' => 'بلا أدوات', 'effect' => 'allow', 'scope_type' => 'global', 'allow_tools' => false, 'enabled' => true]);
        [$said, $exam, $gen] = $this->ask('tasks_all', [['kind' => 'answer', 'answer' => 'لا أستطيع.', 'sources' => []]]);

        $this->assertSame(AskFailures::POLICY_DENIED, $said['failure']);
        $this->assertSame([], $gen->seenEnvelopes);
        $this->assertFalse(Score::counts($said));
    }
}
