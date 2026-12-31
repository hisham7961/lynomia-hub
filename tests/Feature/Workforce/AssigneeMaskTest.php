<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\AuditEntry;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\Orders;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/**
 * **الموظفُ الرقميُّ مسؤولُ المهمّة، فيُحجب بحجب «المسؤول».** عمودُه `assignee_deployment_id` ليس حقلاً معلناً في
 * السجلّ، فكان يمرّ خاماً من كلِّ مخرجٍ يمشي على الحقول المعلنة وحدَها. والقراءةُ فقط ليست حجباً.
 */
class AssigneeMaskTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    private const M = '/api/mobile/v1/';

    private const NAME = 'سَعدان الرقميّ';

    private AiDeployment $d;

    private Task $t;

    protected function setUp(): void
    {
        parent::setUp();
        $this->d = $this->hired(['name' => self::NAME]);
        $this->t = Task::query()->findOrFail($this->reviewed($this->d)->task_id);
        $this->travel(1)->minutes();   // مدى سجلِّ التدقيق ينتهي قبل «الآن»
    }

    /** يرى المهامَّ والمخزونَ وسجلَّ التدقيق وله التصدير، وهذا وضعُ حقل المسؤول في دوره. وبلا حصرٍ بشركةٍ ما لم تُسمَّ */
    private function seer(string $mode, array $matrix = self::RIGHTS, array $companies = []): User
    {
        $u = $this->person('قارئ ' . $mode, $companies, $matrix, ['audit' => 1, 'exp' => 1]);
        $this->setRole($u, ['field_rules' => $mode === '' ? [] : ['tasks' => ['assigneeId' => $mode]]]);

        return $u->fresh();
    }

    /** ما يخرج من كلِّ بابٍ للمهمّة الواحدة @return array<string, string> */
    private function doors(User $u): array
    {
        $phone = $this->bearer($this->mobileLogin($u)['access_token']);
        $token = ['Authorization' => 'Bearer ' . $this->apiToken($u)];
        $get = fn (string $url, array $h) => (string) $this->withHeaders($h)->getJson($url)->assertOk()->getContent();
        $id = $this->t->id;
        $out = [
            'قائمةُ الجوال' => $get(self::M . 'tasks', $phone),
            'سجلُّ الجوال' => $get(self::M . 'tasks/' . $id, $phone),
            'مزامنةُ الجوال' => $get(self::M . 'sync/tasks', $phone),
            'بحثُ الجوال' => $get(self::M . 'search?q=' . urlencode($this->t->title), $phone),
            'ردُّ التعديل من الجوال' => (string) $this->withHeaders($phone)->patchJson(self::M . 'tasks/' . $id, ['priority' => 'عالية'])->assertOk()->getContent(),
            'قائمةُ API' => $get('/api/v1/tasks', $token),
            'سجلُّ API' => $get('/api/v1/tasks/' . $id, $token),
        ];
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($u);
        $audit = AuditEntry::query()->where('module', 'tasks')->where('record_id', $id)->where('action', Orders::AUDIT_GIVE)->sole();

        return $out + [
            'تصديرُ CSV' => $this->get(route('m.export', 'tasks'))->assertOk()->streamedContent(),
            'سجلُّ التدقيق' => (string) $this->get(route('audit.index', ['module' => 'tasks']))->assertOk()->getContent(),
            'قيدُ التدقيق' => (string) $this->get(route('audit.show', $audit->id))->assertOk()->getContent(),
            'قائمةُ الويب' => (string) $this->get(route('m.index', 'tasks'))->assertOk()->getContent(),
            'لوحةُ الويب' => (string) $this->get(route('m.board', 'tasks'))->assertOk()->getContent(),
        ];
    }

    public function test_من_حُجب_عنه_المسؤولُ_لا_يصله_الموظفُ_الرقميُّ_من_أيِّ_مخرج(): void
    {
        $leaks = [];
        foreach ($this->doors($this->seer('hide')) as $door => $body) {
            $this->assertStringContainsString($this->t->title, self::plain($body), $door . ': المهمّةُ نفسُها أمامه');
            if (str_contains($body, $this->d->id) || str_contains($body, substr($this->d->id, 0, 13))) $leaks[] = $door . ': معرّفُه';
            if (str_contains(self::plain($body), self::NAME)) $leaks[] = $door . ': اسمُه';
        }
        $this->assertSame([], $leaks);
    }

    public function test_ومن_له_القراءةُ_فقط_يراه_باسمه(): void
    {
        $out = $this->doors($this->seer('ro'));
        foreach (['قائمةُ الجوال', 'سجلُّ الجوال', 'مزامنةُ الجوال', 'ردُّ التعديل من الجوال', 'قائمةُ API', 'سجلُّ API'] as $door) {
            $this->assertStringContainsString($this->d->id, $out[$door], $door);
        }
        foreach (['سجلُّ التدقيق', 'قيدُ التدقيق'] as $door) $this->assertStringContainsString(self::NAME, $out[$door], $door);
        // والاسمُ في `refs` كأسماء بقيّة المراجع، فالبطاقةُ لا تقول «موظف رقمي» بلا اسمه
        foreach (['قائمةُ الجوال', 'سجلُّ الجوال', 'ردُّ التعديل من الجوال'] as $door) {
            $names = json_decode($out[$door], true)['refs']['assignee_deployment_id'] ?? [];
            $this->assertCount(1, $names, $door);
            $this->assertSame(self::NAME, $names[$this->d->id] ?? null, $door);
        }
        $this->assertArrayNotHasKey('refs', json_decode($out['سجلُّ API'], true), 'عقدُ /api/v1 كما هو');
    }

    public function test_وشركةٌ_أخرى_لا_ترى_المهمّةَ_أصلاً(): void
    {
        $far = $this->bearer($this->mobileLogin($this->seer('', self::RIGHTS, [$this->beta->id]))['access_token']);
        foreach (['tasks', 'sync/tasks', 'search?q=' . urlencode($this->t->title)] as $url) {
            $body = (string) $this->withHeaders($far)->getJson(self::M . $url)->assertOk()->getContent();
            $this->assertStringNotContainsString($this->t->id, $body, $url);
            $this->assertStringNotContainsString($this->d->id, $body, $url);
        }
        $this->withHeaders($far)->getJson(self::M . 'tasks/' . $this->t->id)->assertNotFound();
        $this->withHeaders($far)->getJson(self::M . 'ops/workforce/tasks/' . $this->t->id)->assertNotFound();
    }

    /** يقرأ المهامَّ ولا يعدّلها ولا يرى مسؤولَها: لا يُقال له إن فيها عملَ موظفٍ رقمي */
    public function test_وصفحةُ_المهمّة_وجولاتُها_وقسمُهم_لا_تقوله(): void
    {
        $url = self::M . 'ops/workforce/tasks/' . $this->t->id;
        $reads = ['tasks' => ['v' => 1]] + self::RIGHTS;
        $masked = $this->seer('hide', $reads);
        $this->setRole($masked, ['flags' => ['aiView' => 1]]);
        $h = $this->bearer($this->mobileLogin($masked->fresh())['access_token']);
        $x = $this->withHeaders($h)->getJson($url)->assertOk()->assertJsonPath('data.task.title', $this->t->title)->json('data');
        $this->assertSame([null, []], [$x['task']['digital'], $x['rounds']]);
        $section = $this->withHeaders($h)->getJson(self::M . 'ops/workforce/' . $this->d->id)->assertOk()->json('data');
        $this->assertSame([self::NAME, null, null], [$section['employee']['name'], $section['runs'][0]['task_id'], $section['runs'][0]['task']], 'القسمُ يعرضه، ولا يقول أيَّ مهمّةٍ بيده');
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->actingAs($masked->fresh())->get(route('m.show', ['tasks', $this->t->id]))->assertOk()->assertSee($this->t->title)->assertDontSee(self::NAME)->assertDontSee('عمل الموظف الرقمي')->assertDontSee('أسندها إلى موظف رقمي');

        // والقراءةُ فقط ليست حجباً
        $ro = $this->bearer($this->mobileLogin($this->seer('ro', $reads))['access_token']);
        $x = $this->withHeaders($ro)->getJson($url)->assertOk()->json('data');
        $this->assertSame([true, self::NAME], [$x['task']['digital'], $x['rounds'][0]['deployment']['name']]);
    }

    /** والحجبُ لا يقطع عملاً: من يُسأل عن الموظف الرقمي يعرف ما بيده، وزميلٌ يُنتظر قرارُه تصله تلك المسودةُ وحدَها */
    public function test_ومن_ينتظره_القرارُ_يصل_مسودتَه(): void
    {
        $url = self::M . 'ops/workforce/tasks/' . $this->t->id;
        $this->setRole($this->lead, ['field_rules' => ['tasks' => ['assigneeId' => 'hide']]]);
        $h = $this->bearer($this->mobileLogin($this->lead->fresh())['access_token']);
        $this->withHeaders($h)->getJson(self::M . 'ops/workforce')->assertOk()->assertJsonPath('data.waiting.0.task_id', $this->t->id)->assertJsonPath('data.employees.0.waiting', 1);
        $this->withHeaders($h)->getJson($url)->assertOk()->assertJsonPath('data.task.digital', true)->assertJsonPath('data.rounds.0.can_decide', true);

        $mate = $this->bearer($this->mobileLogin($this->seer('hide'))['access_token']);
        $this->withHeaders($mate)->getJson($url)->assertOk()->assertJsonPath('data.task.digital', null)->assertJsonPath('data.rounds.0.can_decide', true);
        $run = $this->run1($this->t)->id;
        $this->withHeaders($mate)->postJson(self::M . 'ops/workforce/runs/' . $run . '/accept')->assertOk()->assertJsonPath('data.round.state', 'accepted');
        $this->withHeaders($mate)->getJson($url)->assertOk()->assertJsonPath('data.rounds', []);
        $this->withHeaders($h)->getJson($url)->assertOk()->assertJsonPath('data.rounds.0.state', 'accepted');
    }

    /** «أعد تشغيله» كانت تكتب اسمَ الموظف الرقميّ مكانَ عنوان المهمّة في سجلّ التدقيق، فيقرؤه من حُجب عنه المسؤول */
    public function test_وإعادةُ_تشغيله_تُقيَّد_بعنوان_المهمّة_لا_باسمه(): void
    {
        $r = $this->run1($this->t);
        AiRun::query()->whereKey($r->id)->update(['state' => 'blocked']);
        $this->assertTrue(Orders::again($this->lead->fresh(), $r->fresh(['deployment']))['ok']);
        $this->travel(1)->minutes();
        $a = AuditEntry::query()->where('action', Orders::AUDIT_AGAIN)->sole();
        $this->assertSame([$this->t->id, $this->t->title], [$a->record_id, $a->name]);
        foreach (['hide' => false, 'ro' => true] as $mode => $sees) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->seer($mode));
            foreach ([route('audit.index', ['module' => 'tasks']), route('audit.show', $a->id)] as $url) {
                $this->assertSame($sees, str_contains((string) $this->get($url)->assertOk()->getContent(), self::NAME), $mode . ': ' . $url);
            }
        }
    }

    /** نصٌّ يُقارَن: JSON يكتب العربيةَ بترميز `\u` */
    private static function plain(string $s): string
    {
        return html_entity_decode((string) preg_replace_callback('/\\\\u([0-9a-fA-F]{4})/', fn ($m) => mb_convert_encoding(pack('H*', $m[1]), 'UTF-8', 'UTF-16BE'), $s));
    }
}
