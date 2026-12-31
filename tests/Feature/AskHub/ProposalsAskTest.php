<?php

namespace Tests\Feature\AskHub;

use App\Models\AiProposal;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Models\WorkUpdate;
use App\Support\Ai\Ask\AskMemory;
use App\Support\Ai\Ask\AskPipeline;
use App\Support\Ai\Ask\AskTools;
use App\Support\Ai\Proposals\ProposalService;
use App\Support\Platform\Settings;

/** اقتراحاتُ الذكاء في «اسأل» (C-042)، وصلةُ الدليل بسجلّه وسببٌ لا يسمّي ما حُجب (C-041) */
class ProposalsAskTest extends AskReadyCase
{
    private const QUOTE = 'أنهينا ربطَ واجهة الدفع مع البنك';

    private Project $mine;

    private Project $theirs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mine = Project::query()->where('company_id', $this->alpha->id)->sole();
        $this->theirs = Project::query()->where('company_id', $this->beta->id)->sole();
        Project::query()->update(['status' => 'قيد التنفيذ', 'progress' => 10]);
        $this->editor($this->asker);
    }

    private function editor(User $u): void
    {
        $m = $u->role->matrix;
        foreach (['projects', 'tasks'] as $k) $m[$k]['e'] = 1;
        $u->role->forceFill(['matrix' => $m])->save();
    }

    private function report(Project $p, array $extra = []): WorkUpdate
    {
        return WorkUpdate::create($extra + ['project_id' => $p->id, 'company_id' => $p->company_id, 'work_date' => today()->toDateString(), 'done' => self::QUOTE . ' في ' . $p->name]);
    }

    private function propose(Project $p, WorkUpdate $r, int $value = 60): array
    {
        return ProposalService::propose('project_progress', (string) $p->id, $value, 'التقريرُ يذكر ربطَ البنك', [['module' => 'updates', 'record_id' => (string) $r->id, 'quote' => self::QUOTE]], 80, 'test');
    }

    public function test_دليلٌ_من_شركةٍ_أخرى_أو_بلا_صلةٍ_يُرفض_والصحيحُ_يمرّ(): void
    {
        $r = $this->propose($this->mine, $this->report($this->theirs));
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('شركةٍ أخرى', $r['why']);

        $loose = Project::create(['name' => 'بلا شركة']);
        $r = $this->propose($this->mine, $this->report($loose));
        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('لا صلةَ', $r['why']);
        $this->assertSame(0, AiProposal::count());

        $this->assertTrue($this->propose($this->mine, $this->report($this->mine))['ok']);
        // تقريرٌ على مهمّةٍ في المشروع ولم يُكتب عليه المشروع
        $task = Task::create(['title' => 'الربط', 'project_id' => $this->mine->id]);
        $viaTask = $this->report($this->mine, ['task_id' => $task->id]);
        $viaTask->forceFill(['project_id' => null])->saveQuietly();
        $this->assertTrue($this->propose($this->mine, $viaTask, 70)['ok']);
    }

    public function test_المعلّقُ_على_مشاريعي_ما_أراه_وحدَه(): void
    {
        $this->assertTrue($this->propose($this->mine, $this->report($this->mine))['ok']);
        $this->assertTrue($this->propose($this->theirs, $this->report($this->theirs))['ok']);

        $r = AskTools::run('hub_proposals', ['about' => 'projects'], $this->asker->fresh());

        $this->assertTrue($r['ok'], (string) $r['error']);
        $this->assertSame([(string) $this->mine->id], array_column($r['rows'], 'id'));
        $this->assertSame(['1', 'مشروعُ ألِف 771234', '60'], [$r['measured'][0]['value'], $r['rows'][0]['on'], $r['rows'][0]['proposed']]);
        $this->assertStringNotContainsString('889977', (string) json_encode($r, JSON_UNESCAPED_UNICODE));
        $this->assertSame([], AskTools::run('hub_proposals', ['about' => 'requests'], $this->asker->fresh())['rows']);
        $this->assertSame('open', AiProposal::query()->where('record_id', $this->mine->id)->sole()->status, 'السؤالُ لا يقرّر');
    }

    public function test_ومن_لا_يعدّل_المشاريعَ_لا_يرى_منها_شيئاً(): void
    {
        $this->propose($this->mine, $this->report($this->mine));
        $reader = $this->scopedUser('reader@ask.local', [$this->alpha->id]);

        $r = AskTools::run('hub_proposals', [], $reader);
        $this->assertSame([[], '0'], [$r['rows'], $r['measured'][0]['value']]);
        $this->assertStringContainsString('لا تقل «لا اقتراحات في النظام»', $r['note']);
    }

    public function test_سببٌ_كُتب_من_سجلٍّ_لا_يراه_الموافقُ_لا_يُعرض_عليه(): void
    {
        $report = $this->report($this->mine);
        $this->propose($this->mine, $report);
        $p = AiProposal::query()->sole();
        $this->assertSame('التقريرُ يذكر ربطَ البنك', ProposalService::rationaleFor($this->asker->fresh(), $p));

        $m = $this->asker->role->matrix;
        $m['updates']['v'] = 0;
        $this->asker->role->forceFill(['matrix' => $m])->save();
        $u = $this->asker->fresh();

        $this->assertStringNotContainsString('البنك', ProposalService::rationaleFor($u, $p));
        $this->assertStringNotContainsString('البنك', (string) json_encode(AskTools::run('hub_proposals', [], $u), JSON_UNESCAPED_UNICODE));
        $this->assertStringNotContainsString('البنك', $this->actingAs($u)->get(route('ai.proposals'))->assertOk()->getContent());
    }

    public function test_والجوابُ_المحفوظُ_يُحجب_متى_سقط_القرارُ_أو_السبب(): void
    {
        $this->propose($this->mine, $this->report($this->mine));
        $u = $this->asker->fresh();
        $gen = new ScriptedGenerator([['kind' => 'tool', 'tool' => 'hub_proposals', 'args' => ['about' => 'projects']], ['kind' => 'answer', 'answer' => 'اقتراحٌ واحد لأن ربطَ البنك انتهى.', 'sources' => [1]]]);
        $res = AskPipeline::ask('ما الاقتراحات المعلقة على مشاريعي؟', $u, $gen);
        $this->assertTrue($res['ok'], (string) $res['message']);
        $t = AskMemory::record($u, null, 'ما الاقتراحات؟', $res);
        $this->assertFalse(AskMemory::turns($u, $t)[0]['hidden']);

        $m = $u->role->matrix;
        $m['updates']['v'] = 0;
        $u->role->forceFill(['matrix' => $m])->save();
        $this->assertTrue(AskMemory::turns($u->fresh(), $t)[0]['hidden']);
    }

    public function test_والطابورُ_مطفأً_لا_يُسقط_ما_فيه(): void
    {
        $this->propose($this->mine, $this->report($this->mine));
        Settings::put('ai.proposals', '0', 'test');
        $this->assertCount(1, AskTools::run('hub_proposals', [], $this->asker->fresh())['rows'], 'ما اقتُرح قبل الإطفاء ما زال ينتظر قراراً في الشاشة');
    }
}
