<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\Approval;
use App\Models\AskThread;
use App\Models\KbArticle;
use App\Models\PolicyAck;
use App\Models\Project;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Ai\Ask\AskFailures;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Ask\WithoutAModel;
use App\Support\Collaboration\Inbox;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Source;

/** **«ماذا ينتظرني؟» بلا نموذج** (C-061): من «صندوقي»، والذكاءُ مطفأ، وبلا صفٍّ في دفتر الاستهلاك */
class WithoutAModelTest extends AskReadyCase
{
    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->project = Project::query()->where('company_id', $this->alpha->id)->orderBy('id')->firstOrFail();
    }

    private function off(): void
    {
        Settings::put('ai.enabled', '0', 'test');
        FeatureRegistry::flush();
    }

    private function task(string $title, ?string $due, array $more = []): Task
    {
        return Task::create($more + ['title' => $title, 'due' => $due, 'assignee_id' => $this->asker->id, 'project_id' => $this->project->id, 'company_id' => $this->alpha->id, 'status' => 'جديدة']);
    }

    private function ask(string $q, ?User $u = null, ?ScriptedGenerator $gen = null): array
    {
        return AskPipeline::ask($q, $u ?? $this->asker->fresh(), $gen ?? new ScriptedGenerator([]));
    }

    public function test_يُجاب_والذكاءُ_مطفأٌ_وبلا_نداءٍ_ولا_صفٍّ_في_الدفتر(): void
    {
        $this->off();
        $this->task('مهمّةٌ فات موعدُها QWXZ-LATE', today()->subDays(3)->toDateString());
        $this->task('مهمّةُ اليوم QWXZ-TODAY', today()->toDateString());
        $this->task('مهمّةٌ لاحقة QWXZ-LATER', today()->addDays(30)->toDateString());
        $gen = new ScriptedGenerator([]);
        $this->app->instance(AskGenerator::class, $gen);

        $r = $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'ماذا ينتظرني؟'])->assertOk();
        $r->assertSee('ينتظرك الآن 3 أمور (متأخر: 1، اليوم: 1، لاحقاً: 1)')->assertSee('فات الموعدُ منذ 3 أيّام')
            ->assertSeeInOrder(['QWXZ-LATE', 'QWXZ-TODAY', 'QWXZ-LATER'])->assertDontSee('لا توليدَ حقيقيّاً');
        $this->assertSame([], $gen->seenEnvelopes);
        $this->assertSame(0, DB::table('ai_usage_events')->count(), 'سؤالٌ بلا نموذجٍ كُتب في دفتر الاستهلاك');
        // والأثرُ يقول من سأل وبماذا أُجيب
        $this->assertStringContainsString('hub_waiting', (string) DB::table('audits')->where('action', 'سؤالُ مساعدِ Hub')->orderByDesc('id')->value('after'));

        $t = AskThread::query()->sole();
        $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $t->id]))->assertOk()->assertSee('QWXZ-LATE')->assertSee('افتح «صندوقي»');

        // وما سواه يبقى يحتاج المساعد
        $this->assertSame(AskFailures::UNAVAILABLE, $this->ask('كم مشروعاً متأخّراً لدينا؟')['failure']);
    }

    public function test_ومع_الذكاءِ_العاملِ_لا_يُنادى_نموذج(): void
    {
        $gen = new ScriptedGenerator([]);
        $r = $this->ask('ما مهامي؟', null, $gen);
        $this->assertTrue($r['ok']);
        $this->assertSame('لا شيءَ من المهام ينتظرك الآن.', $r['answer']);
        $this->assertSame([], $gen->seenEnvelopes);
    }

    public function test_الصفحةُ_تعرض_زرَّه_ولو_كان_المساعدُ_مطفأً(): void
    {
        $this->off();
        $html = (string) $this->actingAs($this->asker)->get(route('ask.index'))->assertOk()->assertSee('ولا يحتاج المساعد')->getContent();
        $this->assertMatchesRegularExpression('/<button class="btn p" data-ask-submit>ماذا ينتظرني؟/u', $html);
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function waiting(): iterable
    {
        foreach ([
            'ماذا ينتظرني؟' => [], 'ما الذي ينتظرني الآن؟' => [], 'وش ينتظرني' => [], 'شنو ينطرني اليوم؟' => ['when' => 'today'], 'هل ينتظرني شيء؟' => [], 'ما في صندوقي؟' => [],
            'مهامي' => ['what' => 'tasks'], 'ما هي مهامّي؟' => ['what' => 'tasks'], 'ما مهامي اليوم؟' => ['what' => 'tasks', 'when' => 'today'], 'اعرض مهامي المتأخّرة' => ['what' => 'tasks', 'when' => 'overdue'],
            'ذكّرني بمهامي لهذا الأسبوع' => ['what' => 'tasks', 'when' => 'week'], 'كم مهمّةً عندي؟' => ['what' => 'tasks'], 'ما المهامُّ التي لديّ؟' => ['what' => 'tasks'],
            'ما الموافقاتُ التي تنتظرني؟' => ['what' => 'approvals'], 'موافقاتي' => ['what' => 'approvals'], 'ما الذي يحتاج إلى موافقتي؟' => ['what' => 'approvals'], 'ما الطلبات التي تنتظرني اليوم؟' => ['what' => 'approvals', 'when' => 'today'],
            'المطلوب منّي' => [], 'ما المطلوبُ منّي اليوم؟' => ['when' => 'today'], 'ماذا عندي اليوم؟' => ['when' => 'today'], 'صباح الخير، ماذا لديّ اليوم؟' => ['when' => 'today'], 'ما المتأخّرُ لديّ؟' => ['when' => 'overdue'],
            'ما اجتماعاتي هذا الأسبوع؟' => ['what' => 'meetings', 'when' => 'week'], 'هل لديّ اجتماعٌ اليوم؟' => ['what' => 'meetings', 'when' => 'today'], 'مهامي واجتماعاتي اليوم' => ['when' => 'today'],
        ] as $q => $args) yield $q => [$q, $args];
    }

    /** @param array<string, string> $args */
    #[DataProvider('waiting')]
    public function test_يُعرف_السؤالُ_بكلماته(string $q, array $args): void
    {
        $this->assertSame($args, WithoutAModel::asks($q));
    }

    /** @return iterable<string, array{string}> */
    public static function others(): iterable
    {
        foreach (['ما مهام علي؟', 'مهام عليّ المتأخرة', 'ما مهامي في مشروع العيادة؟', 'مهامي ومهام أحمد', 'ماذا ينتظر محمد؟', 'ما المهام المتأخرة؟', 'ما الموافقات المعلّقة؟', 'ما مهام اليوم؟', 'ما المشاريع المتأخّرة لديّ؟',
            'كم مشروعاً عندي؟', 'ما مهامي المنجزة؟', 'ما مهامي الأسبوع القادم؟', 'ما مهامي غداً؟', 'لماذا تأخّرت مهامي؟', 'ماذا لدينا؟', 'ماذا عندي؟', 'كم ينتظرني من مال؟', 'من ينتظرني؟ وما رصيده؟', 'أنشئ مهمة لي', 'أغلق مهامي', 'وافق على ما ينتظرني',
            'ما ينتظرني من عقود تنتهي؟', 'مهامي 5', 'لخّص هذا العقد', 'اليوم', 'ما', '؟'] as $q) yield $q => [$q];
    }

    /** كلمةٌ واحدةٌ لا نعرفها تجعله سؤالاً آخر: لا يُجاب بما هو أوسعُ منه أو أضيق */
    #[DataProvider('others')]
    public function test_وما_سواه_يذهب_إلى_النموذج(string $q): void
    {
        $this->assertNull(WithoutAModel::asks($q));
    }

    public function test_لا_يظهر_ما_ليس_له_ولا_اسمُ_ما_لا_يفتحه(): void
    {
        $other = $this->scopedUser('other@ask.local', [$this->alpha->id]);
        $this->task('مهمّةُ غيره QWXZ-OTHERS', today()->toDateString(), ['assignee_id' => $other->id]);
        // أُسندت إليه وهي في شركةٍ ليست له: تُعدّ في صندوقه، ولا يُسمّى ما لا يُفتح له
        $theirs = Project::query()->where('company_id', $this->beta->id)->orderBy('id')->firstOrFail();
        $this->task('مهمّةُ شركةٍ أخرى QWXZ-BETA', today()->toDateString(), ['project_id' => $theirs->id, 'company_id' => $this->beta->id]);
        $r = $this->ask('ماذا ينتظرني؟');
        $this->assertStringContainsString('أمر واحد', $r['answer']);
        $this->assertStringNotContainsString('QWXZ', json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame(route('portal.me'), $r['waiting']['items'][0]['url'], 'ما لا يفتحه لا يُحال إلى بابه');

        $this->task('مهمّتي QWXZ-MINE', today()->toDateString());
        $this->assertStringContainsString('QWXZ-MINE', $this->ask('ماذا ينتظرني؟')['answer']);
        $this->asker->role->update(['field_rules' => ['tasks' => ['title' => 'hide']]]);
        $this->assertStringNotContainsString('QWXZ', json_encode($this->ask('ماذا ينتظرني؟'), JSON_UNESCAPED_UNICODE), 'عنوانٌ محجوبٌ عن دوره');
    }

    public function test_والوحدةُ_المسحوبةُ_لا_تُقرأ_وبلا_حقِّ_السؤال_لا_جواب(): void
    {
        $this->task('مهمّتي QWXZ-MINE', today()->toDateString());
        $none = $this->scopedUser('notasks@ask.local', [$this->alpha->id], ['projects']);
        $this->task('مهمّةُ من لا وحدةَ له QWXZ-NONE', today()->toDateString(), ['assignee_id' => $none->id]);
        $this->assertSame('لا شيءَ ينتظرك الآن.', $this->ask('ماذا ينتظرني؟', $none)['answer']);

        $this->asker->role->update(['flags' => []]);
        $this->assertSame(AskFailures::UNAUTHORIZED, $this->ask('ماذا ينتظرني؟')['failure']);
        $this->actingAs($this->asker->fresh())->post(route('ask.run'), ['q' => 'ماذا ينتظرني؟'])->assertForbidden();
    }

    /** المبلغُ واسمُ العميل في سبب العنصر حقولٌ لم تُفحص، فلا تُنقل */
    public function test_لا_مبلغَ_ولا_سببَ_في_الجواب(): void
    {
        $this->asker->role->update(['flags' => $this->asker->role->flags + ['approve' => 1]]);
        Approval::create(['title' => 'اعتمادُ شراء QWXZ-APP', 'type' => 'شراء', 'amount' => 48210, 'currency' => 'KWD', 'approver_id' => $this->asker->id, 'status' => 'معلق', 'company_id' => $this->alpha->id, 'due' => today()->toDateString()]);
        $r = $this->ask('ما الموافقات التي تنتظرني؟');
        $this->assertStringContainsString('QWXZ-APP', $r['answer']);
        $this->assertDoesNotMatchRegularExpression('/48.?210/', json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertArrayNotHasKey('why', $r['waiting']['items'][0]);
        $this->assertArrayNotHasKey('act', $r['waiting']['items'][0], 'لا اعتمادَ من الجواب');
    }

    public function test_الجوابُ_المحفوظُ_يُخفى_حين_يُسحب_ما_سُمّي_فيه(): void
    {
        $this->task('مهمّتي QWXZ-MINE', today()->toDateString());
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'ماذا ينتظرني؟'])->assertOk();
        $t = AskThread::query()->sole();
        $this->asker->update(['companies' => [$this->beta->id]]);
        $this->actingAs($this->asker->fresh())->get(route('ask.index', ['thread' => $t->id]))->assertOk()->assertDontSee('QWXZ-MINE')->assertSee('أُخفي الجواب');
    }

    /** ونطاقُه كما هو، والسجلُّ نفسُه خرج منه */
    public function test_وجوابٌ_سمّى_سجلّاً_نُقل_إلى_شركةٍ_أخرى_يُخفى(): void
    {
        $task = $this->task('مهمّتي QWXZ-MINE', today()->toDateString());
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'ماذا ينتظرني؟'])->assertOk();
        $t = AskThread::query()->sole();
        $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $t->id]))->assertSee('QWXZ-MINE');
        $theirs = Project::query()->where('company_id', $this->beta->id)->orderBy('id')->firstOrFail();
        $task->update(['company_id' => $this->beta->id, 'project_id' => $theirs->id]);
        $this->actingAs($this->asker)->get(route('ask.index', ['thread' => $t->id]))->assertOk()->assertDontSee('QWXZ-MINE')->assertSee('أُخفي الجواب');
    }

    /** مصدرٌ سقط لا يُقال عنه «لا شيء»، ومصدرٌ بلغ أقصى ما يُقرأ يُقال كم قُرئ منه */
    public function test_ما_لم_يُقرأ_يُسمّى(): void
    {
        for ($i = 0; $i < 31; $i++) $this->task("مهمّة {$i}", today()->subDays(1)->toDateString());
        $r = $this->ask('ما مهامي؟');
        $this->assertStringContainsString('قُرئ من المهام 30 وقد يكون غيرُها', $r['answer']);
        $this->assertTrue($r['partial']);
        $this->assertStringContainsString('وبقي 20 أمراً في «صندوقي»', $r['answer']);
        $this->assertStringNotContainsString('قد يكون', $this->ask('ما اجتماعاتي؟')['answer'], 'قصُّ المهامّ لا يعني من سأل عن اجتماعاته');

        Cache::flush();
        DB::listen(function ($q) {
            if (preg_match('/from [`"]tasks[`"].*assignee_id/', $q->sql)) throw new \RuntimeException('سقط المصدر');
        });
        $r = $this->ask('ما مهامي؟');
        $this->assertStringContainsString('لم أجد فيما قُرئ شيئاً من المهام ينتظرك.', $r['answer']);
        $this->assertStringContainsString('تعذّرت الآن قراءةُ: المهام', $r['answer']);
        $this->assertTrue($r['partial']);
    }

    /** السقفُ لا يُسكت الأعجل: تذكرةٌ من شهرٍ أولى من عشرين فُتحت اليوم */
    public function test_سقفُ_التذاكر_لا_يُخفي_أقدمَها(): void
    {
        $open = fn (string $subject, int $days) => tap(Ticket::create(['subject' => $subject, 'assignee_id' => $this->asker->id, 'status' => 'جديدة', 'company_id' => $this->alpha->id]),
            fn ($t) => DB::table('tickets')->where('id', $t->id)->update(['created_at' => now()->subDays($days)]));
        $open('تذكرةٌ من شهر QWXZ-OLD', 30);
        for ($i = 0; $i < 21; $i++) $open("تذكرةُ اليوم {$i}", 0);
        $r = $this->ask('ماذا ينتظرني؟');
        $this->assertStringContainsString('QWXZ-OLD', $r['answer']);
        $this->assertStringContainsString('قُرئ من التذاكر 20 وقد يكون غيرُها', $r['answer']);
    }

    /** وما أقرّ به صاحبُه لا يملأ النافذةَ فيُسقط ما لم يُقرّ به */
    public function test_ما_قرأه_لا_يُخفي_ما_لم_يقرأه(): void
    {
        $article = fn (string $title, int $days) => tap(KbArticle::create(['title' => $title, 'must_read' => 1, 'ver' => '1.0', 'status' => 'منشور', 'company_id' => $this->alpha->id]),
            fn ($a) => DB::table('kb_articles')->where('id', $a->id)->update(['created_at' => now()->subDays($days)]));
        $article('دليلٌ لم يُقرأ QWXZ-UNREAD', 90);
        for ($i = 0; $i < 40; $i++) {
            $a = $article("دليلٌ قُرئ {$i}", 1);
            PolicyAck::create(['title' => $a->title, 'src_module' => 'kb', 'record_id' => $a->id, 'ver' => '1.0', 'user_id' => $this->asker->id, 'ack_at' => now(), 'status' => 'مُقرّة']);
        }
        // ونصٌّ حُدّث بعد قراءته يعود
        DB::table('kb_articles')->where('title', 'دليلٌ قُرئ 7')->update(['ver' => '2.0', 'title' => 'دليلٌ حُدّث QWXZ-NEWER']);
        $r = $this->ask('ماذا ينتظرني؟');
        $this->assertStringContainsString('QWXZ-UNREAD', $r['answer']);
        $this->assertStringContainsString('QWXZ-NEWER', $r['answer']);
        $this->assertStringNotContainsString('دليلٌ قُرئ', $r['answer']);
    }

    /** ما يُقال للقارئ عن سقفِ كلِّ مصدرٍ هو سقفُه في الاستعلام نفسِه */
    public function test_سقوفُ_المصادر_المعلنةُ_هي_المفروضة(): void
    {
        $src = Source::read(Inbox::class);
        foreach (Inbox::SOURCES as $name => [$label, $most]) {
            if ($most === null || $name === 'acks') continue;
            $this->assertSame(1, preg_match('/protected static function ' . $name . '\(.*?\n    \}/s', $src, $m), "المصدرُ [{$name}] بلا دالّة");
            preg_match_all('/->(?:limit|take)\((\d+)\)/', $m[0], $n);
            $this->assertSame($most, (int) min(array_map('intval', $n[1])), "سقفُ «{$label}» المعلنُ غيرُ المفروض");
        }
    }

    public function test_سؤالٌ_في_محادثةٍ_عن_سجلٍّ_لا_يُجاب_بالصندوق(): void
    {
        $gen = new ScriptedGenerator([['kind' => 'answer', 'answer' => 'جوابٌ عن المشروع [#1].', 'sources' => [1]]]);
        $this->app->instance(AskGenerator::class, $gen);
        $this->actingAs($this->asker)->post(route('ask.run'), ['module' => 'projects', 'id' => (string) $this->project->id, 'q' => 'ماذا ينتظرني؟'])->assertOk()->assertSee('جوابٌ عن المشروع');
        $this->assertCount(1, $gen->seenEnvelopes);
    }

    /** والنموذجُ يقرأ الصندوقَ نفسَه لما هو أوسعُ من ذلك، وأرقامُه منه */
    public function test_النموذجُ_يقرأ_الصندوقَ_نفسَه_بأداة(): void
    {
        $this->task('مهمّتي QWXZ-MINE', today()->subDays(2)->toDateString());
        $gen = new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_waiting', 'args' => ['what' => 'tasks']],
            ['kind' => 'answer', 'answer' => 'عليك مهمّةٌ واحدة QWXZ-MINE تأخّرت [#1].', 'sources' => [1]]]);
        $r = $this->ask('رتّب لي مهامي بحسب أثرها', null, $gen);
        $this->assertTrue($r['ok'], (string) $r['message']);
        $this->assertStringContainsString('QWXZ-MINE', $gen->everythingSeen());
        $this->assertStringContainsString('ينتظرني: متأخر', $gen->everythingSeen());
        $this->assertStringContainsString('خارجَ المتاح', (string) AskToolRegistry::current()->refusal('hub_waiting', ['what' => 'salaries'], $this->asker));
    }
}
