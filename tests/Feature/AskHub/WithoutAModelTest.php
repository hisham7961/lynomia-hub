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
use App\Support\Ai\Ask\Tools\WaitingTool;
use App\Support\Ai\Ask\WithoutAModel;
use App\Support\Collaboration\Inbox;
use App\Support\Platform\FeatureRegistry;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

    /** سؤالٌ عمّا ينتظر صاحبَه، بصيغٍ يكتبها الناس، وما يُطلب من الصندوق له */
    private const WAITING = [
        'ماذا ينتظرني؟' => [], 'ما الذي ينتظرني الآن؟' => [], 'وش ينتظرني' => [], 'هل ينتظرني شيء؟' => [], 'ما في صندوقي؟' => [], 'ما الأمور التي تنتظرني؟' => [], 'أريد أن أعرف ما ينتظرني' => [],
        'ايه اللي مستنيني؟' => [], 'شنو اللي ناطرني؟' => [], 'وش اللي منتظرني؟' => [], 'المطلوب منّي' => [], 'ما الأشياء المطلوبة مني؟' => [], 'ما المتأخّرُ لديّ؟' => ['when' => 'overdue'], 'ما ينتظرني خلال الأسبوع؟' => ['when' => 'week'],
        'شنو ينطرني اليوم؟' => ['when' => 'today'], 'ما المطلوبُ منّي اليوم؟' => ['when' => 'today'], 'ماذا عندي اليوم؟' => ['when' => 'today'], 'صباح الخير، ماذا لديّ اليوم؟' => ['when' => 'today'], 'هلا، شنو عندي هاليوم؟' => ['when' => 'today'],
        'عندي ايه النهاردة؟' => ['when' => 'today'], 'ايه المطلوب مني النهاردة؟' => ['when' => 'today'], 'شو في عندي اليوم؟' => ['when' => 'today'], 'ما عليّ اليوم؟' => ['when' => 'today'], 'ما الذي عليّ إنجازه اليوم؟' => ['when' => 'today'], 'ما مواعيدي اليوم؟' => ['when' => 'today'], 'ما التزاماتي هذا الأسبوع؟' => ['when' => 'week'], 'مهامي واجتماعاتي اليوم' => ['when' => 'today'],
        'مهامي' => ['what' => 'tasks'], 'ما هي مهامّي؟' => ['what' => 'tasks'], 'كم مهمّةً عندي؟' => ['what' => 'tasks'], 'ما المهامُّ التي لديّ؟' => ['what' => 'tasks'], 'ما المهام المطلوبة مني؟' => ['what' => 'tasks'], 'ما المهام المتبقية لدي؟' => ['what' => 'tasks'],
        'المهام المسندة إليّ' => ['what' => 'tasks'], 'المهام المسندة لي' => ['what' => 'tasks'], 'المهام الخاصة بي' => ['what' => 'tasks'], 'المهام اللي عليّ' => ['what' => 'tasks'], 'أبي أشوف مهامي' => ['what' => 'tasks'], 'ممكن تعطيني مهامي؟' => ['what' => 'tasks'], 'ما المطلوب مني من المهام؟' => ['what' => 'tasks'],
        'ما مهامي اليوم؟' => ['what' => 'tasks', 'when' => 'today'], 'مهامي لليوم' => ['what' => 'tasks', 'when' => 'today'], 'السلام عليكم ورحمة الله، ما مهامي اليوم؟' => ['what' => 'tasks', 'when' => 'today'], 'في مهام عندي اليوم؟' => ['what' => 'tasks', 'when' => 'today'],
        'ذكّرني بمهامي لهذا الأسبوع' => ['what' => 'tasks', 'when' => 'week'], 'مهامي للأسبوع' => ['what' => 'tasks', 'when' => 'week'], 'مهام هذا الأسبوع المطلوبة مني' => ['what' => 'tasks', 'when' => 'week'], 'اعرض مهامي المتأخّرة' => ['what' => 'tasks', 'when' => 'overdue'], 'المهام المتأخرة علي' => ['what' => 'tasks', 'when' => 'overdue'], 'هل من مهام متأخرة عندي؟' => ['what' => 'tasks', 'when' => 'overdue'],
        'موافقاتي' => ['what' => 'approvals'], 'ما الموافقاتُ التي تنتظرني؟' => ['what' => 'approvals'], 'ما الموافقات المعلقة عندي؟' => ['what' => 'approvals'], 'ما الذي يحتاج إلى موافقتي؟' => ['what' => 'approvals'], 'ما الذي بانتظار موافقتي؟' => ['what' => 'approvals'],
        'كم طلباً ينتظر موافقتي؟' => ['what' => 'approvals'], 'طلبات تنتظر اعتمادي' => ['what' => 'approvals'], 'كم اعتماد ينتظرني؟' => ['what' => 'approvals'], 'ما الذي ينتظر قراري؟' => ['what' => 'approvals'], 'ما الطلبات التي تنتظرني اليوم؟' => ['what' => 'approvals', 'when' => 'today'],
        'ما اجتماعاتي هذا الأسبوع؟' => ['what' => 'meetings', 'when' => 'week'], 'هل لديّ اجتماعٌ اليوم؟' => ['what' => 'meetings', 'when' => 'today'], 'كم اجتماعاً لدي اليوم؟' => ['what' => 'meetings', 'when' => 'today'],
    ];

    /** كلمةٌ واحدةٌ لا نعرفها تجعله سؤالاً آخر، وكلماتٌ نعرفها قد تسأل عن غير الصندوق: لا يُجاب بما هو أوسعُ منه أو أضيق */
    private const OTHERS = ['ما مهام علي؟', 'مهام عليّ المتأخرة', 'ما مهامي في مشروع العيادة؟', 'مهامي ومهام أحمد', 'ماذا ينتظر محمد؟', 'ما المهام المتأخرة؟', 'ما الموافقات المعلّقة؟', 'ما مهام اليوم؟', 'ما المشاريع المتأخّرة لديّ؟',
        'كم مشروعاً عندي؟', 'ما مهامي المنجزة؟', 'ما مهامي الأسبوع القادم؟', 'ما مهامي غداً؟', 'لماذا تأخّرت مهامي؟', 'ماذا لدينا؟', 'ماذا عندي؟', 'كم ينتظرني من مال؟', 'من ينتظرني؟ وما رصيده؟', 'أنشئ مهمة لي', 'أغلق مهامي', 'وافق على ما ينتظرني',
        'ما ينتظرني من عقود تنتهي؟', 'مهامي 5', 'لخّص هذا العقد', 'اليوم', 'ما', '؟', 'المهام المسندة إلى أحمد', 'المهام المسندة اليوم', 'هل وصلت موافقتي؟', 'ما مهام منى؟', 'ما المطلوب من منى؟', 'هل عندي أمور مهمة؟', 'ما واجباتي؟', 'ملخص اجتماع اليوم', 'مهامي هذا الشهر', 'اعتمد كل ما ينتظرني', 'ما المطلوب من الموظف اليوم؟',
        // سجلٌّ بعينه
        'ما المطلوب مني في اجتماع اليوم؟', 'ما المطلوب مني لاجتماع اليوم؟', 'المطلوب مني باجتماع اليوم', 'ما المطلوب مني في هذه المهمة؟', 'هل هذه المهمة عندي؟', 'ما مهامي من اجتماع اليوم؟', 'لخّص اجتماعاتي هذا الأسبوع', 'ما قراري؟', 'ما قراري في اجتماع اليوم؟', 'ما المهام التي تنتظر موافقتي؟',
        // طلباتُ البيع، والمتأخّراتُ مالاً، وشخصٌ لا شيء
        'كم الطلبات عندي اليوم؟', 'الطلبات المتأخّرة لدي', 'كم المتأخّرات عندي؟', 'من المتأخّر اليوم عندي؟', 'من لديّ اليوم؟'];

    public function test_يُعرف_السؤالُ_بكلماته(): void
    {
        $missed = [];
        foreach (self::WAITING as $q => $args) if (($got = WithoutAModel::asks($q)) !== $args) $missed[$q] = $got;
        $this->assertSame([], $missed);
    }

    public function test_وما_سواه_يذهب_إلى_النموذج(): void
    {
        $this->assertSame([], array_values(array_filter(self::OTHERS, fn (string $q) => WithoutAModel::asks($q) !== null)));
    }

    /** «وما المطلوب مني؟» بعد سؤالٍ عن مشروعٍ سؤالٌ فيه؛ و«ماذا ينتظرني؟» عن الصندوق أينما كُتب */
    public function test_وسؤالٌ_يتبع_ما_قبله_في_المحادثة_ليس_عن_الصندوق(): void
    {
        $this->task('مهمّتي QWXZ-MINE', today()->toDateString());
        $gen = new ScriptedGenerator([['kind' => 'answer', 'answer' => 'المطلوبُ في مشروع الواحة تسليمُه.', 'sources' => []]]);
        $follow = fn (string $q, array $earlier) => AskPipeline::ask($q, $this->asker->fresh(), $gen, $earlier);
        $follow('وما المطلوب مني؟', ['ما وضع مشروع الواحة؟']);
        $this->assertCount(1, $gen->seenEnvelopes);

        $this->assertStringContainsString('QWXZ-MINE', $follow('ماذا ينتظرني؟', ['ما وضع مشروع الواحة؟'])['answer']);
        $this->assertStringContainsString('QWXZ-MINE', $follow('وما المطلوب مني اليوم؟', ['ماذا ينتظرني؟'])['answer']);
        $this->off();
        $this->assertStringContainsString('QWXZ-MINE', $follow('وما المطلوب مني؟', ['ما وضع مشروع الواحة؟'])['answer'], 'والمساعدُ مطفأٌ لا جوابَ سواه');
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

    /** والموعدُ حقلٌ كغيره: من حُجب عن دوره لا يُقال له، ولا يستنتجه من حاويةٍ ولا من ترتيب القائمة */
    public function test_والموعدُ_المحجوبُ_لا_يُقال_ولا_يُستنتج(): void
    {
        $late = today()->subDays(3)->toDateString();
        $one = $this->task('الأولى QWXZ-ONE', $late);
        $two = $this->task('الثانية QWXZ-TWO', null);
        $this->actingAs($this->asker)->post(route('ask.run'), ['q' => 'ماذا ينتظرني؟'])->assertOk()->assertSee('فات الموعدُ منذ 3 أيّام');
        $t = AskThread::query()->sole();

        $this->asker->role->update(['field_rules' => ['tasks' => ['due' => 'hide']]]);
        $this->actingAs($this->asker->fresh())->get(route('ask.index', ['thread' => $t->id]))->assertOk()->assertDontSee('فات الموعدُ')->assertSee('أُخفي الجواب');
        $gen = new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_waiting', 'args' => []], ['kind' => 'answer', 'answer' => 'عليك مهمّتان [#1].', 'sources' => [1]]]);
        $this->ask('رتّب لي مهامي بحسب أثرها', null, $gen);
        $order = function () use ($late, $gen): array {
            $r = $this->ask('ماذا ينتظرني؟');
            $this->assertStringContainsString('ينتظرك الآن أمران (موعدُه محجوبٌ عن دورك: 2).', $r['answer']);
            foreach ([$gen->everythingSeen(), json_encode([$r['answer'], $r['waiting'], $r['sources']], JSON_UNESCAPED_UNICODE)] as $told) {
                $this->assertStringContainsString('QWXZ-ONE', $told);
                foreach ([$late, 'فات الموعد', 'متأخر"', 'متأخر:', 'بلا موعد"', 'بلا موعد:', '"days_left"'] as $hidden) $this->assertStringNotContainsString($hidden, $told);
            }

            return array_column($r['waiting']['items'], 'title');
        };
        $was = $order();
        $one->update(['due' => null]);
        $two->update(['due' => $late]);
        $this->assertSame($was, $order(), 'ترتيبُ القائمة دلّ على الأعجل');

        $this->assertSame('لم أجد فيما قُرئ متأخّراً ممّا ينتظرك. وما حُجب عن دورك موعدُه: أمران.', $this->ask('ما المتأخّر لديّ؟')['answer']);
        $this->assertStringNotContainsString('بلا موعد', $this->ask('ما مهامي اليوم؟')['answer']);
    }

    /** ونوعٌ له موعدٌ في الصندوق معلنٌ حقلُه */
    public function test_وحقولُ_المواعيد_قائمةٌ_في_وحداتها(): void
    {
        foreach (WaitingTool::DUE as $kind => [$module, $field]) {
            $this->assertContains($field, array_column((array) (hub_mod($module)['fields'] ?? []), 'key'), $kind);
        }
        preg_match_all("/'kind' => '(\w+)'[^\]]*?'due' => (?!null)/su", Source::read(Inbox::class), $m);
        $this->assertSame([], array_diff(array_unique($m[1]), array_keys(WaitingTool::DUE)), 'نوعٌ له موعدٌ ولم يُعلن حقلُه في WaitingTool::DUE');
        $this->assertGreaterThan(6, count(array_unique($m[1])));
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
        $this->actingAs($this->owner);      // ينقله من له الشركتان، لا هو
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

    /** محادثةٌ مفتوحةٌ في تبويبٍ تنبض كلَّ سبعِ ثوانٍ: نبضُها لا يُحسب من حدِّ الأسئلة */
    public function test_ونبضُ_محادثةٍ_مفتوحةٍ_لا_يردّ_السؤال(): void
    {
        $this->actingAs($this->owner);
        for ($i = 0; $i < 25; $i++) $this->get(route('dm.since', $this->employee->id))->assertOk();
        for ($i = 0; $i < 20; $i++) $this->post(route('ask.run'), ['q' => 'ماذا ينتظرني؟'])->assertOk();
        $this->post(route('ask.run'), ['q' => 'ماذا ينتظرني؟'])->assertStatus(429);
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
