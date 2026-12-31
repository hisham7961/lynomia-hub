<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Models\AiProposal;
use App\Models\AiRun;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Mobile\MatchesMobileSpec;

/** ما كان من الويب وحدَه يُفعل من الجوال بالخدمة نفسِها: الشروطُ والإسنادُ والسحبُ وإعادةُ المتعثّر والحكمُ على المتابعة */
class MobileActionsTest extends DigitalCase
{
    use InteractsWithMobileAuth, MatchesMobileSpec;

    private const M = '/api/mobile/v1/ops/workforce';

    private const FOLLOW = ['followup' => ['title' => 'مراجعة طلب كريم الشمس', 'why' => 'يكفي 3 أيام']] + self::DRAFT;

    private function phone(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    private function far(): User
    {
        return $this->person('مدير باء', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1, 'aiView' => 1]);
    }

    /** يؤكّد هويّته للشروط وحدَها، كما يفعل التطبيقُ بعد 428 */
    private function confirm(string $purpose): void
    {
        $this->postJson('/api/mobile/v1/auth/step-up', ['purpose' => $purpose, 'credential' => 'Secret!2026x'])->assertOk();
    }

    private static function says(TestResponse $r): string
    {
        return (string) $r->json('message') . ' ' . json_encode($r->json('details'), JSON_UNESCAPED_UNICODE);
    }

    private function draft(array $x = []): AiDeployment
    {
        $r = Staff::create($this->boss, $this->terms($x));
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));

        return $r['deployment']->fresh();
    }

    // ── الشروط ──

    public function test_إشعارُ_الشروط_يحمل_شاشتَه_ولا_يُقرأ_بعد_أن_تخرج_الشركةُ_من_يده(): void
    {
        $d = $this->draft(['name' => 'سَعدان الرقميّ']);
        $h = $this->phone($this->lead);
        $n = $h->getJson('/api/mobile/v1/notifications')->assertOk()->json('data.notifications.0');
        $this->assertStringContainsString('تنتظر موافقتك', $n['text']);
        $this->assertSame([null, 'workforce', $d->id], [$n['target'], $n['screen']['name'], $n['screen']['params']['id']]);
        $h->getJson('/api/mobile/v1/notifications/' . $n['id'] . '/target')->assertOk()->assertJsonPath('data.screen.name', 'workforce')->assertJsonPath('data.screen.params.id', $d->id);

        $this->lead->forceFill(['companies' => [$this->beta->id]])->save();
        $body = (string) $h->getJson('/api/mobile/v1/notifications')->assertOk()->getContent();
        $this->assertStringNotContainsString('سَعدان الرقميّ', (string) json_encode(json_decode($body, true), JSON_UNESCAPED_UNICODE));
    }

    public function test_الشروطُ_المنتظرةُ_تُقرأ_وتُعتمد_من_الجوال_بتأكيد_الهوية_وببصمة_ما_قُرئ(): void
    {
        $d = $this->draft();
        $v = $d->versions()->sole();
        $url = self::M . '/' . $d->id . '/terms/' . $v->id;

        // كاتبُها يقرؤها ويُقال له لماذا لا يعتمدها، ولا يصل بها إلى التصعيد
        $w = $this->phone($this->boss)->getJson(self::M . '/' . $d->id)->assertOk();
        $w->assertJsonPath('data.terms', null)->assertJsonPath('data.draft.id', $v->id)->assertJsonPath('data.draft.can_decide', false)->assertJsonPath('data.draft.why_not', 'كتبتها أنت، فيعتمدها غيرك');
        $this->postJson($url, ['decision' => 'approve', 'seal' => $v->seal()])->assertForbidden();

        $h = $this->phone($this->lead);
        $x = $h->getJson(self::M . '/' . $d->id)->assertOk()->json('data.draft');
        $this->assertSame([true, null, '1.0000', '5.0000', 1], [$x['can_decide'], $x['why_not'], $x['run_cap'], $x['month_cap'], $x['number']]);
        $this->assertSame(['ما سينفد من المخزون ومتى'], array_column($x['skills'], 'label'));

        $ask = $h->postJson($url, ['decision' => 'approve', 'seal' => $x['seal']])->assertStatus(428)->assertJsonPath('code', 'STEP_UP_REQUIRED');
        $this->assertSame('draft', $v->fresh()->state);
        $this->confirm($ask->json('details.purpose'));

        // عُدّلت بعد أن قرأها: لا يُعتمد ما لم يره، ويُقال له بكودٍ يعيد به القراءة
        $this->travel(5)->seconds();
        $this->assertTrue(Staff::draft($this->boss->fresh(), $d, $this->terms(['month_cap' => '9']))['ok']);
        $h->postJson($url, ['decision' => 'approve', 'seal' => $x['seal']])->assertStatus(409)->assertJsonPath('code', 'VERSION_CONFLICT');
        $this->assertSame('draft', $v->fresh()->state);
        $h->postJson($url, ['decision' => 'approve'])->assertStatus(422);

        $seal = $h->getJson(self::M . '/' . $d->id)->json('data.draft.seal');
        $key = ['Idempotency-Key' => 'terms-1'];
        $h->postJson($url, ['decision' => 'approve', 'seal' => $seal], $key)->assertOk()->assertJsonPath('data.terms.state', 'approved')->assertJsonPath('data.employee.state', 'active');
        $h->postJson($url, ['decision' => 'approve', 'seal' => $seal], $key)->assertOk()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame([$v->id, 'active', (string) $this->lead->id], [$d->fresh()->version_id, $d->fresh()->state, (string) $v->fresh()->decided_by]);
        $this->assertSame(1, DB::table('audits')->where('action', Staff::AUDIT_APPROVE)->count());
        $h->getJson(self::M . '/' . $d->id)->assertOk()->assertJsonPath('data.draft', null)->assertJsonPath('data.terms.month_cap', '9.0000');
        $h->postJson($url, ['decision' => 'approve', 'seal' => $seal])->assertStatus(422);   // حُسمت من قبل
    }

    public function test_رفضُ_الشروط_من_الجوال_بسببه(): void
    {
        $this->hired();
        $d = AiDeployment::query()->sole();
        $new = $this->person('مسؤول آخر', [$this->alpha->id]);
        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['responsible' => (string) $new->id]))['ok']);
        $v = $d->versions()->where('state', 'draft')->sole();
        $h = $this->phone($new);
        $url = self::M . '/' . $d->id . '/terms/' . $v->id;
        $this->confirm('action:workforce:terms');
        $this->assertStringContainsString('اكتب سبب الرفض', self::says($h->postJson($url, ['decision' => 'reject'])->assertStatus(422)));
        // من سُمّي فيها وحدَها لا يفتحه بعد الرفض: يعود له ما قرّره بلا بطاقته
        $h->postJson($url, ['decision' => 'reject', 'why' => 'لا أعمل على المخزون'])->assertOk()->assertJsonPath('data.terms.state', 'rejected')->assertJsonPath('data.terms.note', 'لا أعمل على المخزون')->assertJsonPath('data.employee', null);
        $this->assertSame(['active', 'approved'], [$d->fresh()->state, $d->fresh()->version->state]);
        $h->getJson(self::M . '/' . $d->id)->assertForbidden();
    }

    // ── العمل ──

    /** الحقُّ أوّلاً: من لا يحسمها يُقال له ذلك، وما حُسم يُقال إنه حُسم، ولا تُطلب كلمةُ مرورٍ في الحالين. ومن الويب كذلك */
    public function test_كلمةُ_المرور_لا_تُطلب_ممّن_لا_يحسم_ولا_على_نسخةٍ_حُسمت(): void
    {
        $d = $this->hired();
        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['name' => 'سعد']))['ok']);
        $waiting = (string) Staff::waitingTerms($d)->id;
        $viewer = $this->person('ناظر', [$this->alpha->id], self::RIGHTS, ['aiView' => 1]);
        $say = function (User $u, string $version, array $in = ['decision' => 'approve', 'seal' => 'x']) use ($d): array {
            $r = $this->phone($u)->postJson(self::M . "/{$d->id}/terms/{$version}", $in);
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();

            return [$r->getStatusCode(), $r->json('code')];
        };
        $web = function (User $u, string $version) use ($d): string {
            session()->forget('stepup.ok_until');
            $r = $this->actingAs($u)->from('/ai')->post(route('ai.workforce.decide', [$d->id, $version]), ['decision' => 'approve', 'seal' => 'x']);
            $to = (string) $r->headers->get('Location');
            $err = (string) session('err');
            $this->flushSession();
            $this->app['auth']->forgetGuards();

            return str_contains($to, '/stepup') ? 'كلمة المرور' : $err;
        };
        // لا يحسمها أصلاً، ولا يعرف من الردّ أحُسمت أم لا
        foreach ([$waiting, (string) $d->version_id] as $v) {
            $this->assertSame([403, 'FORBIDDEN'], $say($viewer, $v));
            $this->assertSame('لا تملك اعتماد شروطه', $web($viewer, $v));
        }
        // وكاتبُها لا يعتمدها هو، منتظِرةً كانت أو محسومة
        foreach ([$waiting, (string) $d->version_id] as $v) $this->assertSame([[403, 'FORBIDDEN'], 'كتبتها أنت، فيعتمدها غيرك'], [$say($this->boss, $v), $web($this->boss, $v)]);
        // ومن يحسمها: المحسومةُ يُقال إنها حُسمت، والمنتظِرةُ تُسأل كلمتُها
        $this->assertSame([[422, 'VALIDATION_FAILED'], 'هذه النسخة حُسمت من قبل'], [$say($this->lead, (string) $d->version_id), $web($this->lead, (string) $d->version_id)]);
        $this->assertSame([[428, 'STEP_UP_REQUIRED'], 'كلمة المرور'], [$say($this->lead, $waiting), $web($this->lead, $waiting)]);
        // وكتابةُ الشروط لمن يديره وحدَه: لا تُطلب كلمةُ مرور غيره
        session()->forget('stepup.ok_until');
        $this->actingAs($this->lead)->from('/ai')->post(route('ai.workforce.terms', $d->id), $this->terms())->assertRedirect('/ai')->assertSessionHas('err', 'لا تملك كتابة شروطه');
    }

    public function test_يُسنَد_إليه_عملٌ_جديدٌ_من_الجوال_بمشروعٍ_يراه_من_يُسند(): void
    {
        $d = $this->hired();
        $mine = Project::query()->where('company_id', $this->alpha->id)->orderBy('id')->firstOrFail();
        $theirs = Project::query()->where('company_id', $this->beta->id)->orderBy('id')->firstOrFail();
        $h = $this->phone($this->lead);
        $give = $h->getJson(self::M . '/' . $d->id)->assertOk()->json('data.give');
        $this->assertTrue($give['needs_project']);
        $this->assertContains((string) $mine->id, array_column($give['projects'], 'id'));
        $this->assertNotContains((string) $theirs->id, array_column($give['projects'], 'id'));

        $url = self::M . '/' . $d->id . '/tasks';
        $this->assertStringContainsString('اختر المشروع', self::says($h->postJson($url, ['title' => 'ماذا سينفد؟'])->assertStatus(422)));
        $this->assertStringContainsString('المشروع خارج ما تراه', self::says($h->postJson($url, ['title' => 'ماذا سينفد؟', 'project' => (string) $theirs->id])->assertStatus(422)));
        $body = ['title' => 'ماذا سينفد؟', 'what' => 'الأصنافُ الأسرع', 'due' => '2027-01-05', 'project' => (string) $mine->id];
        $x = $h->postJson($url, $body, ['Idempotency-Key' => 'g-1'])->assertCreated()->json('data');
        $h->postJson($url, $body, ['Idempotency-Key' => 'g-1'])->assertCreated()->assertHeader('X-Idempotent-Replay', 'true');
        $t = Task::query()->where('title', 'ماذا سينفد؟')->sole();
        $this->assertSame([$t->id, true, 'queued', 1, true], [$x['task']['id'], $x['task']['digital'], $x['rounds'][0]['state'], count($x['rounds']), $x['can_take']]);
        $this->assertSame([$d->id, (string) $mine->id, (string) $this->lead->id, '2027-01-05'], [$t->assignee_deployment_id, (string) $t->project_id, (string) $t->created_by, $t->due->toDateString()]);
        $this->assertStringContainsString('اكتب المطلوب', self::says($h->postJson($url, ['project' => (string) $mine->id])->assertStatus(422)));

        // ومن لا يُسأل عنه ولا يدير المركز يقرأ ولا يُسند
        $viewer = $this->person('يطّلع', [$this->alpha->id], self::RIGHTS, ['aiView' => 1]);
        $v = $this->phone($viewer);
        $v->getJson(self::M . '/' . $d->id)->assertOk()->assertJsonPath('data.give', null);
        $v->postJson($url, $body)->assertForbidden();
        $this->assertSame(1, Task::query()->where('title', 'ماذا سينفد؟')->count());
    }

    public function test_مهمّةٌ_قائمةٌ_تُسنَد_إليه_وتُسحب_منه_من_الجوال(): void
    {
        $d = $this->hired();
        $t = Task::create(['title' => 'راجع المخزون', 'status' => 'جديدة', 'company_id' => $this->alpha->id]);
        $h = $this->phone($this->lead);
        $x = $h->getJson(self::M . '/tasks/' . $t->id)->assertOk()->json('data');
        $this->assertSame([false, false, [$d->id]], [$x['task']['digital'], $x['can_take'], array_column($x['give_to'], 'id')]);
        $h->postJson(self::M . '/' . $d->id . '/tasks', ['task' => $t->id])->assertCreated()->assertJsonPath('data.task.digital', true)->assertJsonPath('data.can_take', true)->assertJsonPath('data.give_to', []);
        $h->postJson(self::M . '/' . $d->id . '/tasks', ['task' => $t->id])->assertStatus(422);
        $this->assertSame([$d->id, 1], [$t->fresh()->assignee_deployment_id, AiRun::query()->count()]);

        // زميلٌ يعدّل المهام ولا يُسأل عنه: يسحبها كما في الويب
        $peer = $this->person('زميل', [$this->alpha->id]);
        $p = $this->phone($peer);
        $this->assertSame([true, []], array_values(array_intersect_key($p->getJson(self::M . '/tasks/' . $t->id)->assertOk()->json('data'), ['can_take' => 1, 'give_to' => 1])));
        $p->postJson(self::M . '/tasks/' . $t->id . '/take', [], ['Idempotency-Key' => 't-1'])->assertOk()->assertJsonPath('data.task.digital', false)->assertJsonPath('data.can_take', false)->assertJsonPath('data.rounds.0.state', 'stopped');
        $p->postJson(self::M . '/tasks/' . $t->id . '/take', [], ['Idempotency-Key' => 't-1'])->assertOk()->assertHeader('X-Idempotent-Replay', 'true');
        $p->postJson(self::M . '/tasks/' . $t->id . '/take')->assertStatus(422);
        $this->assertNull($t->fresh()->assignee_deployment_id);
        $this->assertSame(1, DB::table('audits')->where('action', Orders::AUDIT_TAKE)->count());
    }

    /** المسؤولُ حقلٌ في المهمّة: من ليس له أن يغيّره أو يراه لا يغيّره بسحبها، ولا يُقال له إنها بيد موظفٍ رقمي */
    public function test_من_ليس_له_حقلُ_المسؤول_لا_يسحبها_من_الجوال_ولا_من_الويب(): void
    {
        $r = $this->reviewed($this->hired());
        $human = Task::create(['title' => 'بيد إنسان', 'status' => 'جديدة', 'company_id' => $this->alpha->id, 'assignee_id' => $this->boss->id]);
        foreach (['ro', 'hide'] as $mode) {
            $u = $this->person('زميل ' . $mode, [$this->alpha->id]);
            $this->setRole($u, ['field_rules' => ['tasks' => ['assigneeId' => $mode]]]);
            $h = $this->phone($u->fresh());
            $x = $h->getJson(self::M . '/tasks/' . $r->task_id)->assertOk()->json('data');
            $this->assertSame([$mode === 'ro' ? true : null, false], [$x['task']['digital'], $x['can_take']], $mode);
            $digital = $h->postJson(self::M . '/tasks/' . $r->task_id . '/take')->assertForbidden();
            $other = $h->postJson(self::M . '/tasks/' . $human->id . '/take')->assertForbidden();
            $this->assertSame($digital->json('message'), $other->json('message'), 'الردُّ نفسُه، فلا يُعرف منه بيد من هي');
            $this->assertFalse(Orders::take($u->fresh(), $r->task_id)['ok']);
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            $this->actingAs($u->fresh())->post(route('ai.workforce.take', $r->task_id))->assertSessionHas('err');
            $this->get(route('m.show', ['tasks', $r->task_id]))->assertOk()->assertDontSee('اسحب المهمة منه');
        }
        $this->assertNotNull(Task::query()->findOrFail($r->task_id)->assignee_deployment_id);

        // ومن يُسأل عن هذا الموظف يعرف عملَه، فيسحبها ولو كان الحقلُ محجوباً في دوره
        $this->setRole($this->lead, ['field_rules' => ['tasks' => ['assigneeId' => 'hide']]]);
        $this->phone($this->lead->fresh())->postJson(self::M . '/tasks/' . $r->task_id . '/take')->assertOk();
    }

    /** والإسنادُ كتابةٌ للمسؤول، جديدةً كانت المهمّةُ أو قائمة: ردٌّ واحدٌ لا يتبدّل بحالها، قبل أن تُقرأ. من الجوال والويب */
    public function test_ومن_ليس_له_حقلُ_المسؤول_لا_يُسند_إلى_موظفٍ_رقميّ(): void
    {
        $d = $this->hired();
        $new = fn (array $x = []) => Task::create(['title' => 'قائمة', 'status' => 'جديدة', 'company_id' => $this->alpha->id] + $x);
        $busy = $new();
        $busy->forceFill(['assignee_deployment_id' => $this->hired(['name' => 'سَعدان الرقميّ'])->id])->save();
        $free = $new();
        $bodies = [['task' => $free->id], ['task' => $new(['assignee_id' => $this->boss->id])->id], ['task' => $busy->id], ['task' => $new(['status' => 'مكتملة'])->id], ['task' => (string) Str::uuid()], ['task' => 'لا'], ['title' => 'جديدة'], []];
        foreach (['ro', 'hide'] as $mode) {
            $this->setRole($this->lead, ['field_rules' => ['tasks' => ['assigneeId' => $mode]]]);
            $h = $this->phone($this->lead->fresh());
            $said = array_map(fn (array $b) => ($r = $h->postJson(self::M . '/' . $d->id . '/tasks', $b))->getStatusCode() . ' ' . $r->json('code') . ' ' . $r->json('message'), $bodies);
            $this->assertSame(['403 FORBIDDEN مسؤول المهمة ليس لك أن تغيّره'], array_values(array_unique($said)), $mode);
            $h->getJson(self::M . '/' . $d->id)->assertOk()->assertJsonPath('data.employee.can.give', false)->assertJsonPath('data.give', null);
            $h->getJson(self::M . '/tasks/' . $free->id)->assertOk()->assertJsonPath('data.give_to', []);
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            $this->actingAs($this->lead->fresh());
            foreach ($bodies as $b) $this->post(route('ai.workforce.give', $d->id), $b)->assertForbidden()->assertSee('مسؤول المهمة ليس لك أن تغيّره');
            $this->get(route('m.show', ['tasks', $free->id]))->assertOk()->assertDontSee('أسندها إلى موظف رقمي');
            $this->assertFalse(Orders::hand($this->lead->fresh(), $d, $free->id)['ok']);
            $this->app['auth']->forgetGuards();
        }
        $this->assertSame([null, 4, 0], [$free->fresh()->assignee_deployment_id, Task::query()->where('company_id', $this->alpha->id)->count(), DB::table('audits')->where('action', Orders::AUDIT_GIVE)->count()]);

        // ومن له الحقلُ يُسند كما كان
        $this->setRole($this->lead, ['field_rules' => []]);
        $this->phone($this->lead->fresh())->postJson(self::M . '/' . $d->id . '/tasks', ['task' => $free->id])->assertCreated();
    }

    public function test_العملُ_المتوقّفُ_يُعاد_من_الجوال(): void
    {
        $t = $this->given($d = $this->hired(['run_cap' => '0.0010', 'month_cap' => '1']));
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame('blocked', $r->state);

        // زميلٌ يرى المهمّة ولا يُسأل عن الموظف: يراه متوقّفاً ولا يعيده
        $p = $this->phone($this->person('زميل', [$this->alpha->id]));
        $p->getJson(self::M . '/tasks/' . $t->id)->assertOk()->assertJsonPath('data.rounds.0.state', 'blocked')->assertJsonPath('data.rounds.0.can_restart', false);
        $p->postJson(self::M . '/runs/' . $r->id . '/again')->assertForbidden();

        $h = $this->phone($this->lead);
        $h->getJson(self::M . '/tasks/' . $t->id)->assertOk()->assertJsonPath('data.rounds.0.can_restart', true);
        $h->postJson(self::M . '/runs/' . $r->id . '/again', [], ['Idempotency-Key' => 'a-1'])->assertOk()->assertJsonPath('data.round.state', 'queued')->assertJsonPath('data.round.can_restart', false);
        $h->postJson(self::M . '/runs/' . $r->id . '/again', [], ['Idempotency-Key' => 'a-1'])->assertOk()->assertHeader('X-Idempotent-Replay', 'true');
        $h->postJson(self::M . '/runs/' . $r->id . '/again')->assertStatus(422);   // ليس متوقّفاً
        $this->assertSame(1, DB::table('audits')->where('action', Orders::AUDIT_AGAIN)->count());
    }

    // ── المتابعةُ المقترحة ──

    public function test_المتابعةُ_المقترحةُ_تُعتمد_من_الجوال_فتُفتح_مهمّةٌ_واحدة(): void
    {
        $this->replies = [self::FOLLOW];
        $r = $this->reviewed($this->hired(['level' => 2]));
        $h = $this->phone($this->lead);
        $f = $h->getJson(self::M . '/tasks/' . $r->task_id)->assertOk()->json('data.rounds.0.followup');
        $this->assertSame(['مراجعة طلب كريم الشمس', 'open', true, null], [$f['title'], $f['state'], $f['can_decide'], $f['task_id']]);

        // من لا يُنشئ المهامّ يقرأ الاقتراحَ ولا يحكم عليه، ومن لا يرى المصادر لا يعرف به
        $no = $this->phone($this->person('لا ينشئ', [$this->alpha->id], ['tasks' => ['v' => 1, 'e' => 1]] + self::RIGHTS));
        $no->getJson(self::M . '/tasks/' . $r->task_id)->assertOk()->assertJsonPath('data.rounds.0.followup.can_decide', false);
        $no->postJson(self::M . '/runs/' . $r->id . '/followup')->assertForbidden();
        $blind = $this->phone($this->person('بلا مخزون', [$this->alpha->id], ['stock' => ['v' => 0]] + self::RIGHTS));
        $blind->getJson(self::M . '/tasks/' . $r->task_id)->assertOk()->assertJsonPath('data.rounds.0.followup', null);
        $blind->postJson(self::M . '/runs/' . $r->id . '/followup')->assertNotFound();
        $this->assertSame('open', AiProposal::query()->sole()->status);

        $h = $this->phone($this->lead);
        $done = $h->postJson(self::M . '/runs/' . $r->id . '/followup', [], ['Idempotency-Key' => 'f-1'])->assertOk()->json('data.round.followup');
        $h->postJson(self::M . '/runs/' . $r->id . '/followup', [], ['Idempotency-Key' => 'f-1'])->assertOk()->assertHeader('X-Idempotent-Replay', 'true');
        $p = AiProposal::query()->sole();
        $this->assertSame(['applied', false, (string) $p->applied_value], [$done['state'], $done['can_decide'], $done['task_id']]);
        $this->assertSame([(string) $this->lead->id, 'applied'], [(string) $p->decided_by, $p->status]);
        $h->postJson(self::M . '/runs/' . $r->id . '/followup')->assertStatus(422);
        $this->assertSame('review', $r->fresh()->state, 'الحكمُ على المتابعة لا يحسم المسودة');
    }

    public function test_المتابعةُ_المقترحةُ_تُرفض_من_الجوال_بسببها(): void
    {
        $this->replies = [self::FOLLOW];
        $r = $this->reviewed($this->hired(['level' => 2]));
        $h = $this->phone($this->lead);
        $this->assertStringContainsString('اكتب سببَ الرفض', self::says($h->postJson(self::M . '/runs/' . $r->id . '/followup/reject')->assertStatus(422)));
        $h->postJson(self::M . '/runs/' . $r->id . '/followup/reject', ['reason' => 'طُلب أمس'])->assertOk()->assertJsonPath('data.round.followup.state', 'rejected');
        $p = AiProposal::query()->sole();
        $this->assertSame(['rejected', 'طُلب أمس', (string) $this->lead->id], [$p->status, $p->reject_reason, (string) $p->decided_by]);
        $h->postJson(self::M . '/runs/' . $r->id . '/followup')->assertStatus(422);
        $this->assertSame(1, Task::query()->where('title', 'ماذا سينفد قريباً؟')->count());
    }

    /** ما تكتبه المواصفةُ هو ما يصل، لمن يملك كلَّ شيءٍ ولمن حُجب عنه */
    public function test_الردودُ_كما_تصفها_المواصفة(): void
    {
        $this->replies = [self::FOLLOW];
        $r = $this->reviewed($d = $this->hired(['level' => 2]));
        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['month_cap' => '9', 'level' => 2]))['ok']);
        $v = $d->versions()->where('state', 'draft')->sole();
        $masked = $this->person('محجوب', [$this->alpha->id], ['stock' => ['v' => 0]] + self::RIGHTS, ['aiView' => 1]);
        $this->setRole($masked, ['field_rules' => ['tasks' => ['assigneeId' => 'hide']]]);
        foreach ([$this->boss, $masked, $this->lead] as $u) {
            $h = $this->phone($u);
            $this->assertMatchesSpec('mobile.ops.workforce', $h->getJson(self::M)->assertOk());
            $this->assertMatchesSpec('mobile.ops.workforce.show', $h->getJson(self::M . '/' . $d->id)->assertOk());
            $this->assertMatchesSpec('mobile.ops.workforce.task', $h->getJson(self::M . '/tasks/' . $r->task_id)->assertOk());
        }
        $this->confirm('action:workforce:terms');
        $this->assertMatchesSpec('mobile.ops.workforce.terms', $h->postJson(self::M . '/' . $d->id . '/terms/' . $v->id, ['decision' => 'approve', 'seal' => $v->seal()])->assertOk());
        $this->assertMatchesSpec('mobile.ops.workforce.followup', $h->postJson(self::M . '/runs/' . $r->id . '/followup')->assertOk());
        $this->assertMatchesSpec('mobile.ops.workforce.return', $h->postJson(self::M . '/runs/' . $r->id . '/return', ['why' => 'أكمل'])->assertOk());
        $this->assertMatchesSpec('mobile.ops.workforce.take', $h->postJson(self::M . '/tasks/' . $r->task_id . '/take')->assertOk());
        $this->assertMatchesSpec('mobile.ops.workforce.give', $h->postJson(self::M . '/' . $d->id . '/tasks', ['task' => $r->task_id])->assertCreated());
        $hold = $this->assertMatchesSpec('mobile.ops.workforce.hold', $h->postJson(self::M . '/holds', ['scope' => 'deployment', 'deployment' => $d->id, 'why' => 'مراجعة'])->assertCreated())->json('data.hold.id');
        $this->assertMatchesSpec('mobile.ops.workforce', $h->getJson(self::M)->assertOk());
        $this->assertMatchesSpec('mobile.ops.workforce.lift', $h->postJson(self::M . '/holds/' . $hold . '/lift', ['why' => 'انتهت'])->assertOk());
    }

    // ── العزل ──

    public function test_مديرُ_شركةٍ_أخرى_لا_يصل_إلى_شيءٍ_منها(): void
    {
        $this->replies = [self::FOLLOW];
        $r = $this->reviewed($d = $this->hired(['level' => 2]));
        $this->assertTrue(Staff::draft($this->boss, $d, $this->terms(['month_cap' => '9']))['ok']);
        $v = $d->versions()->where('state', 'draft')->sole();
        $h = $this->phone($this->far());
        $this->confirm('action:workforce:terms');
        $h->postJson(self::M . '/' . $d->id . '/terms/' . $v->id, ['decision' => 'approve', 'seal' => $v->seal()])->assertNotFound();
        $h->postJson(self::M . '/' . $d->id . '/tasks', ['title' => 'x'])->assertNotFound();
        $h->postJson(self::M . '/tasks/' . $r->task_id . '/take')->assertNotFound();
        $h->postJson(self::M . '/runs/' . $r->id . '/again')->assertNotFound();
        $h->postJson(self::M . '/runs/' . $r->id . '/followup')->assertNotFound();
        $h->postJson(self::M . '/runs/' . $r->id . '/followup/reject', ['reason' => 'x'])->assertNotFound();
        $this->assertSame(['draft', 'review', 'open', $d->id], [$v->fresh()->state, $r->fresh()->state, AiProposal::query()->sole()->status, Task::query()->findOrFail($r->task_id)->assignee_deployment_id]);

        // ونسخةٌ من موظفٍ آخر لا تُحسم من باب هذا
        $other = $this->draft(['name' => 'ثانٍ']);
        $l = $this->phone($this->lead);
        $this->confirm('action:workforce:terms');
        $l->postJson(self::M . '/' . $d->id . '/terms/' . $other->versions()->sole()->id, ['decision' => 'reject', 'why' => 'x'])->assertNotFound();
        $l->postJson(self::M . '/' . $d->id . '/terms/لا-معرّف', ['decision' => 'reject', 'why' => 'x'])->assertNotFound();
    }

    /** لا كلمةَ إنجليزيةً في رسائل هذا القسم: الحقلُ باسمه والتاريخُ بصيغته */
    public function test_رسائلُ_القسم_عربيةٌ_كلُّها(): void
    {
        $r = $this->reviewed($d = $this->hired());
        $terms = self::M . '/' . ($w = $this->draft(['name' => 'ثانٍ']))->id . '/terms/' . $w->versions()->sole()->id;
        $h = $this->phone($this->lead);
        $long = str_repeat('س', 5000);
        $hold = $h->postJson(self::M . '/holds', ['scope' => 'deployment', 'deployment' => $d->id, 'why' => 'مراجعة'])->assertCreated()->json('data.hold.id');
        foreach ([
            [$terms, []], [$terms, ['decision' => 'x', 'seal' => ['x'], 'why' => $long]], [$terms, ['decision' => 'approve']], [$terms, ['decision' => 'approve', 'seal' => $long]], [$terms, ['decision' => 'reject']],
            [self::M . '/holds/' . $hold . '/lift', []], [self::M . '/holds/' . $hold . '/lift', ['why' => $long]],
            [self::M . '/holds', []], [self::M . '/holds', ['scope' => 'x', 'why' => $long]], [self::M . '/holds', ['scope' => 'deployment', 'why' => 'x']], [self::M . '/holds', ['scope' => 'company', 'why' => 'x']],
            [self::M . '/runs/' . $r->id . '/return', []], [self::M . '/runs/' . $r->id . '/return', ['why' => $long]],
            [self::M . '/' . $d->id . '/tasks', ['title' => $long, 'what' => $long, 'due' => 'غداً', 'task' => 'x']],
            [self::M . '/' . $d->id . '/tasks', ['title' => ['x'], 'project' => 'x']],
        ] as [$url, $body]) {
            $says = self::says($h->postJson($url, $body)->assertStatus(422));
            preg_match_all('/"[a-z_.]+":/', $says, $keys);
            $this->assertDoesNotMatchRegularExpression('/[A-Za-z]{2,}/', str_replace($keys[0], '', $says), $url . ' ' . json_encode(array_keys($body)));
        }
    }
}
