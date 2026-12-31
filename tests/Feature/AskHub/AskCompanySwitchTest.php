<?php

namespace Tests\Feature\AskHub;

use App\Contracts\AskGenerator;
use App\Models\AskThread;
use App\Models\AskTurn;
use App\Models\Client;
use App\Models\Incident;
use App\Models\Project;
use App\Models\Task;
use App\Models\Ticket;
use App\Models\User;
use App\Support\Ai\Ask\AskMemory;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** (C-023) الجوابُ المحفوظُ يعرف عن أيِّ شركةٍ كان: من بدّل شركتَه لا يقرأ رقمَ الأخرى تحت اسمها، على الويب والجوال */
class AskCompanySwitchTest extends AskReadyCase
{
    use InteractsWithMobileAuth;

    private User $both;

    protected function setUp(): void
    {
        parent::setUp();
        $this->both = $this->scopedUser('both@ask.local', [$this->alpha->id, $this->beta->id]);
    }

    private function says(string $answer, string $tool, array $args): void
    {
        $this->app->bind(AskGenerator::class, fn () => new ScriptedGenerator([['kind' => 'tool', 'tool' => $tool, 'args' => $args],
            ['kind' => 'answer', 'answer' => $answer, 'sources' => []]]));
    }

    private function project(string $company): string
    {
        return (string) Project::query()->where('company_id', $company)->sole()->id;
    }

    /** مشاريعُ شركةٍ واحدة: قراءةٌ تُعرف سجلّاتُها */
    private function of(string $company): array
    {
        return ['module' => 'projects', 'filters' => [['field' => 'companyId', 'op' => 'eq', 'value' => $company]]];
    }

    private function onWeb(?AskThread $t, string $answer, string $tool, array $args): AskThread
    {
        $this->says($answer, $tool, $args);
        $this->actingAs($this->both)->post(route('ask.run'), ['q' => 'سؤال', 'thread' => $t?->id])->assertOk()->assertSee($answer);

        return AskThread::query()->where('user_id', $this->both->id)->sole();
    }

    private function pick(string $company): void
    {
        $this->actingAs($this->both)->post(route('company.switch'), ['company' => $company])->assertSessionHas('hub.company', $company);
    }

    /** @param list<string> $shown @param list<string> $gone */
    private function assertPage(AskThread $t, array $shown, array $gone): void
    {
        $html = (string) $this->actingAs($this->both)->get(route('ask.index', ['thread' => $t->id]))->assertOk()->getContent();
        foreach ($shown as $s) $this->assertStringContainsString($s, $html);
        foreach ($gone as $s) $this->assertStringNotContainsString($s, $html);
        $this->assertSame(count($gone), substr_count($html, AskMemory::OTHER_COMPANY));
        $this->assertStringNotContainsString(AskMemory::BEYOND_RIGHTS, $html, 'لم يُسحب حقّ، فلا يُقال إنه سُحب');
    }

    public function test_تبديلُ_الشركة_يُخفي_أجوبةَ_الأخرى_ويعيدها(): void
    {
        $t = $this->onWeb(null, 'QWXZ-ALPHA', 'hub_list', $this->of($this->alpha->id));
        $this->onWeb($t, 'QWXZ-BETA', 'hub_list', $this->of($this->beta->id));
        $this->onWeb($t, 'QWXZ-ALL', 'hub_count', ['module' => 'projects']);

        $this->assertPage($t, ['QWXZ-ALPHA', 'QWXZ-BETA', 'QWXZ-ALL'], []);
        $this->pick($this->alpha->id);
        $this->assertPage($t, ['QWXZ-ALPHA'], ['QWXZ-BETA', 'QWXZ-ALL']);
        $this->pick($this->beta->id);
        $this->assertPage($t, ['QWXZ-BETA'], ['QWXZ-ALPHA', 'QWXZ-ALL']);
        $this->pick('');
        $this->assertPage($t, ['QWXZ-ALPHA', 'QWXZ-BETA', 'QWXZ-ALL'], []);
    }

    /** جوابٌ أُعطي للتوّ والشركةُ مختارة لا يختفي بإعادة فتح الصفحة، ويختفي حين تُختار غيرُها */
    public function test_ما_سُئل_عنه_تحت_الشركة_يبقى_تحتها(): void
    {
        $this->pick($this->alpha->id);
        $t = $this->onWeb(null, 'QWXZ-COUNT', 'hub_count', ['module' => 'projects']);

        $this->assertPage($t, ['QWXZ-COUNT'], []);
        $this->pick($this->beta->id);
        $this->assertPage($t, [], ['QWXZ-COUNT']);
        $this->pick('');
        $this->assertPage($t, ['QWXZ-COUNT'], []);
    }

    /** والحقُّ المسحوبُ يُقال عنه حقّ. وشركةٌ خرجت من نطاقه لا تبقى «مختارة» فتُخفي ما بقي له */
    public function test_والحقُّ_المسحوبُ_يُقال_عنه_حقّ(): void
    {
        $t = $this->onWeb(null, 'QWXZ-ALPHA', 'hub_list', $this->of($this->alpha->id));
        $this->onWeb($t, 'QWXZ-BETA', 'hub_list', $this->of($this->beta->id));
        $this->pick($this->alpha->id);
        $this->both->forceFill(['companies' => [$this->beta->id]])->save();
        $this->both = $this->both->fresh();

        $this->actingAs($this->both)->get(route('ask.index', ['thread' => $t->id]))->assertOk()->assertSee('QWXZ-BETA')
            ->assertDontSee('QWXZ-ALPHA')->assertSee(AskMemory::BEYOND_RIGHTS)->assertDontSee(AskMemory::OTHER_COMPANY);
    }

    /** شركاتُ كلِّ مصدر: من عمود السجلّ، ومن أبيه، وممّا أعلنته أداتُه، وكلُّ النطاق لِما لا سجلَّ له */
    public function test_المحادثةُ_تحفظ_شركاتِ_ما_قرأته(): void
    {
        $a = $this->project($this->alpha->id);
        $b = $this->project($this->beta->id);
        $under = Incident::create(['title' => 'عطل', 'project_id' => $b]);
        $loose = Task::create(['title' => 'بلا شركة']);
        $onProject = Task::create(['title' => 'لم تُكتب شركتُها', 'project_id' => $b]);
        $ofClient = Ticket::create(['subject' => 'لم تُكتب شركتُها', 'client_id' => Client::create(['name' => 'عميل', 'company_id' => $this->alpha->id])->id]);
        $this->assertSame([null, null], [$onProject->fresh()->company_id, $ofClient->fresh()->company_id]);
        $save = function (User $u, array $source): ?array {
            $t = AskMemory::record($u, null, 'سؤال', ['ok' => true, 'answer' => 'جواب', 'sources' => [$source]]);

            return AskTurn::query()->where('thread_id', $t?->id)->sole()->sources[0]['companies'];
        };
        $all = collect([$this->alpha->id, $this->beta->id])->map('strval')->sort()->values()->all();

        $this->assertSame([$this->alpha->id], $save($this->both, ['tool' => 'hub_list', 'module' => 'projects', 'ids' => [$a]]));
        $this->assertEqualsCanonicalizing($all, $save($this->both, ['tool' => 'hub_search', 'module' => null, 'ids' => [$a, $b], 'refs' => ["projects:{$a}", "projects:{$b}"]]));
        $this->assertSame([$this->beta->id], $save($this->both, ['tool' => 'hub_list', 'module' => 'incidents', 'ids' => [$under->id]]), 'الحادثةُ من مشروعها');
        $this->assertSame([$this->beta->id], $save($this->both, ['tool' => 'hub_sales_change', 'module' => 'sales', 'seen' => ['companies' => [$this->beta->id]]]));
        $this->assertSame([$this->alpha->id], $save($this->both, ['tool' => 'hub_list', 'module' => 'companies', 'ids' => [$this->alpha->id]]));
        $this->assertSame([], $save($this->both, ['tool' => 'hub_list', 'module' => 'tasks', 'ids' => [$loose->id]]), 'سجلٌّ بلا شركةٍ ليس لأحدها');
        $this->assertSame([$this->beta->id], $save($this->both, ['tool' => 'hub_list', 'module' => 'tasks', 'ids' => [$loose->id, $onProject->id]]), 'ومشروعُه لشركةٍ فهو عنها');
        $this->assertSame([$this->alpha->id], $save($this->both, ['tool' => 'hub_list', 'module' => 'tickets', 'ids' => [$ofClient->id]]));
        $written = Task::create(['title' => 'كُتبت شركتُها', 'company_id' => $this->alpha->id, 'project_id' => $b]);
        $this->assertSame([$this->alpha->id], $save($this->both, ['tool' => 'hub_list', 'module' => 'tasks', 'ids' => [$written->id]]), 'والمكتوبةُ تُصدَّق');
        $this->assertSame([], $save($this->both, ['tool' => 'hub_modules', 'module' => null]));
        $this->assertSame([], $save($this->both, ['tool' => 'hub_count', 'module' => 'restores']), 'وحدةٌ ليست بيانَ شركة');
        $this->assertSame($all, $save($this->both, ['tool' => 'hub_count', 'module' => 'projects']), 'عدٌّ بلا سجلّات: عن كلِّ نطاقه');
        $this->assertNull($save($this->owner, ['tool' => 'hub_count', 'module' => 'projects']), 'وغيرُ المقيَّد: عن كلِّ الشركات');
    }

    /** جوابٌ من قراءتين: واحدةٌ من شركةٍ أخرى تكفي لإخفائه */
    public function test_ومصدرٌ_واحدٌ_من_غيرها_يكفي(): void
    {
        $t = AskMemory::record($this->both, null, 'سؤال', ['ok' => true, 'answer' => 'QWXZ-TWO', 'sources' => array_map(
            fn (string $c) => ['tool' => 'hub_list', 'module' => 'projects', 'ids' => [$this->project($c)]], [$this->alpha->id, $this->beta->id])]);

        $this->assertPage($t, ['QWXZ-TWO'], []);
        $this->pick($this->alpha->id);
        $this->assertPage($t, [], ['QWXZ-TWO']);
    }

    public function test_غيرُ_المقيَّد_بشركاتٍ_كغيره(): void
    {
        $t = AskMemory::record($this->owner, null, 'كم مشروعاً؟', ['ok' => true, 'answer' => 'QWXZ-EVERY', 'sources' => [['tool' => 'hub_count', 'module' => 'projects']]]);

        $page = fn () => $this->actingAs($this->owner)->get(route('ask.index', ['thread' => $t->id]))->assertOk();
        $page()->assertSee('QWXZ-EVERY');
        $this->actingAs($this->owner)->post(route('company.switch'), ['company' => $this->alpha->id]);
        $page()->assertDontSee('QWXZ-EVERY')->assertSee(AskMemory::OTHER_COMPANY);
    }

    /** جوابٌ حُفظ قبل أن تُحفظ الشركاتُ معه تحكمه الصلاحيّةُ وحدَها، كما كان */
    public function test_جوابٌ_قديمٌ_بلا_شركاتٍ_لا_يُدّعى_عليه(): void
    {
        $t = AskMemory::record($this->both, null, 'سؤال', ['ok' => true, 'answer' => 'QWXZ-OLD', 'sources' => [['tool' => 'hub_count', 'module' => 'projects']]]);
        $turn = AskTurn::query()->where('thread_id', $t->id)->sole();
        $turn->forceFill(['sources' => array_map(fn ($s) => array_diff_key($s, ['companies' => 1, 'picked' => 1]), $turn->sources)])->save();

        $this->pick($this->alpha->id);
        $this->assertPage($t, ['QWXZ-OLD'], []);
    }

    public function test_وعلى_الجوال_بترويسته(): void
    {
        $this->travelTo(now()->addMinute()->startOfMinute());
        $h = $this->bearer($this->mobileLogin($this->both)['access_token']);
        $ask = function (string $answer, string $tool, array $args, array $more = [], ?string $thread = null) use ($h) {
            $this->says($answer, $tool, $args);

            return $this->postJson('/api/mobile/v1/ask', ['q' => 'سؤال', 'thread' => $thread], $h + $more)->assertOk()->json('data.thread');
        };
        $alpha = ['X-Lynomia-Company' => $this->alpha->id];
        $beta = ['X-Lynomia-Company' => $this->beta->id];

        $thread = $ask('QWXZ-ALPHA', 'hub_list', $this->of($this->alpha->id));
        $ask('QWXZ-UNDER-BETA', 'hub_count', ['module' => 'projects'], $beta, $thread);
        $ask('QWXZ-ALL', 'hub_count', ['module' => 'projects'], [], $thread);
        $read = fn (array $more) => array_map(fn ($x) => [$x['answer'], $x['hidden'], $x['hidden_note']],
            $this->getJson("/api/mobile/v1/ask/threads/{$thread}", $h + $more)->assertOk()->json('data.turns'));
        $gone = [null, true, AskMemory::OTHER_COMPANY];
        $a = ['QWXZ-ALPHA', false, null];
        $b = ['QWXZ-UNDER-BETA', false, null];
        $all = ['QWXZ-ALL', false, null];

        $this->assertSame([$a, $b, $all], $read([]));
        $this->assertSame([$a, $gone, $gone], $read($alpha));
        $this->assertSame([$gone, $b, $gone], $read($beta), 'وما قُرئ تحت ترويسةٍ ليس إلا عن شركتها');
        $this->assertSame([$a, $b, $all], $read(['X-Lynomia-Company' => '00000000-0000-4000-8000-000000000000']), 'وترويسةٌ خارج نطاقه تُتجاهَل');
    }
}
