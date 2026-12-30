<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Models\AiHold;
use App\Models\AiRun;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Judge;
use App\Support\Ai\Workforce\Runner;
use App\Support\Platform\CompanyFeatures;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** الشاشةُ وصفحةُ المهمّة والجوال: ما يُعرض لكلِّ قارئ، وما يُردّ */
class ScreensTest extends DigitalCase
{
    use InteractsWithMobileAuth;

    private const M = '/api/mobile/v1/ops/workforce';

    private function sure(User $u): static
    {
        $this->actingAs($u)->post('/stepup', ['answer' => 'Secret!2026x', 'next' => '/']);

        return $this;
    }

    private function phone(User $u): static
    {
        return $this->withHeaders($this->bearer($this->mobileLogin($u)['access_token']));
    }

    private function far(): User
    {
        return $this->person('مدير باء', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1, 'aiView' => 1]);
    }

    public function test_الويب_من_كتابة_الشروط_إلى_قبول_المسودة(): void
    {
        $this->sure($this->boss)->actingAs($this->boss)->post(route('ai.workforce.store'), $this->terms())->assertRedirect()->assertSessionHas('ok');
        $d = AiDeployment::query()->sole();
        $v = $d->versions()->sole();
        $this->get(route('ai.workforce.show', $d->id))->assertOk()->assertSee('شروط تنتظر الاعتماد')->assertDontSee('✓ اعتمد الشروط');
        $this->post(route('ai.workforce.decide', [$d->id, $v->id]), ['decision' => 'approve'])->assertSessionHas('err');

        // من سيُسأل عنه يفتح القسم ليعتمد، وليس مديراً للذكاء
        $this->sure($this->lead)->actingAs($this->lead)->get(route('ai.workforce'))->assertOk()->assertSee('شروط سعد، النسخة 1');
        $this->get(route('ai.workforce.show', $d->id))->assertOk()->assertSee('✓ اعتمد الشروط');
        $this->post(route('ai.workforce.decide', [$d->id, $v->id]), ['decision' => 'approve'])->assertSessionHas('err', fn (string $why) => str_contains($why, 'تغيّرت الشروط'));   // بلا بصمةِ ما رآه
        $this->post(route('ai.workforce.decide', [$d->id, $v->id]), ['decision' => 'approve', 'seal' => $v->seal()])->assertSessionHas('ok');
        // المهمّةُ في سجلّ الوحدة تطلب مشروعاً، فيطلبه نموذجُ الإسناد
        $project = \App\Models\Project::query()->where('company_id', $this->alpha->id)->firstOrFail();
        $this->post(route('ai.workforce.give', $d->id), ['title' => 'ماذا سينفد؟'])->assertSessionHasErrors('project');
        $this->post(route('ai.workforce.give', $d->id), ['title' => 'ماذا سينفد؟', 'project' => $project->id])->assertSessionHas('ok');
        $t = Task::query()->where('title', 'ماذا سينفد؟')->sole();
        Runner::tick();

        $this->get(route('ai.workforce'))->assertOk()->assertSee('ينتظر قرارك')->assertSee('ماذا سينفد؟')->assertSee('0.0005 دولار')->assertDontSee('USD');
        $this->get(route('m.show', ['tasks', $t->id]))->assertOk()->assertSee('موظف رقمي')->assertSee('والمقترح طلب 88 وحدة')->assertSee('✓ اقبلها وأكمل المهمة');
        $r = $this->run1($t);
        $this->post(route('ai.workforce.return', $r->id), ['why' => 'اذكر التاريخ'])->assertSessionHas('ok');
        Runner::tick();
        $this->get(route('m.show', ['tasks', $t->id]))->assertOk()->assertSee('طُلب منه إصلاح: اذكر التاريخ')->assertSee('الجولات السابقة');
        $this->post(route('ai.workforce.accept', $this->run1($t)->id))->assertSessionHas('ok');
        $this->assertSame('مكتملة', $t->fresh()->status);
        $this->post(route('ai.workforce.hold'), ['scope' => 'deployment', 'deployment' => $d->id, 'why' => 'أراجعه'])->assertSessionHas('ok');
        $this->get(route('ai.workforce'))->assertOk()->assertSee('موقوف')->assertSee('أراجعه');
        $this->get(route('ai.workforce.show', $d->id))->assertOk()->assertSee('ارفع الإيقاف');
        $this->post(route('ai.workforce.lift', AiHold::query()->sole()->id), ['why' => 'انتهيت'])->assertSessionHas('ok');
    }

    public function test_كتابةُ_الشروط_واعتمادُها_يطلبان_تأكيدَ_الهوية(): void
    {
        $this->actingAs($this->boss)->post(route('ai.workforce.store'), $this->terms())->assertRedirectContains('stepup');
        $this->assertSame(0, AiDeployment::query()->count());
    }

    public function test_من_صفحة_المهمّة_تُسند_وتُسحب(): void
    {
        $d = $this->hired();
        $t = Task::create(['title' => 'راجع المخزون', 'status' => 'جديدة', 'company_id' => $this->alpha->id]);
        $this->actingAs($this->lead)->get(route('m.show', ['tasks', $t->id]))->assertOk()->assertSee('أسندها إلى موظف رقمي');
        $peer = $this->person('زميل', [$this->alpha->id]);
        $this->actingAs($peer)->get(route('m.show', ['tasks', $t->id]))->assertOk()->assertDontSee('أسندها إلى موظف رقمي');
        $this->actingAs($this->lead)->post(route('ai.workforce.give', $d->id), ['task' => $t->id])->assertSessionHas('ok');
        $this->assertSame($d->id, $t->fresh()->assignee_deployment_id);
        $this->post(route('ai.workforce.take', $t->id))->assertSessionHas('ok');
        $this->assertNull($t->fresh()->assignee_deployment_id);
        // ولا يُكتب من نموذج المهمّة ولا من واجهتها
        $this->put(route('m.update', ['tasks', $t->id]), ['title' => 'راجع المخزون', 'assignee_deployment_id' => $d->id]);
        $this->assertNull($t->fresh()->assignee_deployment_id);
    }

    public function test_شركةٌ_أخرى_ودورٌ_بلا_وحدةٍ_لا_يصلان_من_الويب(): void
    {
        $r = $this->reviewed($d = $this->hired());
        $far = $this->far();
        $this->actingAs($far)->get(route('ai.workforce'))->assertOk()->assertDontSee('سعد')->assertDontSee('ماذا سينفد');
        $this->get(route('ai.workforce.show', $d->id))->assertNotFound();
        $this->post(route('ai.workforce.hold'), ['scope' => 'deployment', 'deployment' => $d->id, 'why' => 'x'])->assertNotFound();
        $this->post(route('ai.workforce.accept', $r->id))->assertSessionHas('err');
        $peer = $this->person('زميل بلا مركز', [$this->alpha->id]);
        $this->actingAs($peer)->get(route('ai.workforce'))->assertForbidden();

        // مديرُ ذكاءٍ في الشركة نفسها بلا مهامّ ولا مخزون: يرى الموظفَ ولا يرى عنوانَ مهمّته ولا مسودتَه
        $blind = $this->person('مدير بلا وحدات', [$this->alpha->id], ['fin' => ['v' => 0]], ['aiAdmin' => 1, 'aiView' => 1]);
        $this->actingAs($blind)->get(route('ai.workforce'))->assertOk()->assertSee('سعد')->assertDontSee('ماذا سينفد قريباً');
        $this->get(route('ai.workforce.show', $d->id))->assertOk()->assertDontSee('ماذا سينفد قريباً')->assertDontSee('والمقترح طلب');
        $noStock = $this->person('يرى المهمة لا المخزون', [$this->alpha->id], ['stock' => ['v' => 0]] + self::RIGHTS);
        $page = $this->actingAs($noStock)->get(route('m.show', ['tasks', $r->task_id]))->assertOk()->assertSee('مصادر لا تراها');
        $page->assertDontSee('والمقترح طلب')->assertDontSee('✓ اقبلها');
        $this->assertSame('review', $r->fresh()->state);
    }

    public function test_الكلفةُ_لمن_يراها(): void
    {
        $this->reviewed($d = $this->hired());
        $viewer = $this->person('يطّلع', [$this->alpha->id], self::RIGHTS, ['aiView' => 1]);
        $this->actingAs($viewer)->get(route('ai.workforce'))->assertOk()->assertSee('سعد')->assertDontSee('0.0005')->assertDontSee('>⏸️ إيقاف<', false);
        $this->assertNull($this->phone($viewer)->getJson(self::M . '/' . $d->id)->assertOk()->json('data.employee.cost'));
    }

    public function test_القدرةُ_المطفأةُ_تُقال_ولا_نموذجَ_كتابة(): void
    {
        $this->hired();
        CompanyFeatures::set($this->owner, Judge::FEATURE, (string) $this->alpha->id, false, 'إيقاف');
        $this->actingAs($this->boss)->get(route('ai.workforce'))->assertOk()->assertSee('لا يعمل الآن')->assertDontSee('اكتب شروطه');
    }

    public function test_قائمةُ_المهام_وصفحاتُ_البشر_لا_تعرضه_إنساناً(): void
    {
        $this->reviewed($d = $this->hired(['name' => 'سَعدان الرقميّ']));
        foreach ([route('m.index', 'hr'), '/team', '/workload', '/team-tracking'] as $url) {
            $res = $this->actingAs($this->owner)->get($url);
            if ($res->status() === 404) continue;
            $res->assertDontSee('سَعدان الرقميّ');
        }
        $this->phone($this->lead)->getJson('/api/mobile/v1/ops/options/users')->assertOk()->assertJsonMissing(['name' => 'سَعدان الرقميّ'])->assertJsonMissing(['id' => $d->id]);
        $this->actingAs($this->owner)->get(route('m.index', 'tasks'))->assertOk();
    }

    // ── الجوال ──

    public function test_الجوالُ_يقرأ_ويوقف_ويحسم(): void
    {
        $r = $this->reviewed($d = $this->hired());
        $h = $this->phone($this->lead);
        $h->getJson('/api/mobile/v1/ops/overview')->assertOk()->assertJsonPath('data.access.workforce', true);
        $h->getJson(self::M)->assertOk()->assertJsonPath('data.employees.0.name', 'سعد')->assertJsonPath('data.employees.0.waiting', 1)->assertJsonPath('data.employees.0.cost.month', '0.0005')
            ->assertJsonPath('data.waiting.0.run_id', $r->id)->assertJsonPath('data.waiting.0.kind', 'review');
        $h->getJson(self::M . '/' . $d->id)->assertOk()->assertJsonPath('data.terms.level', 1)->assertJsonPath('data.runs.0.id', $r->id);
        $x = $h->getJson(self::M . '/tasks/' . $r->task_id)->assertOk()->assertJsonPath('data.rounds.0.can_decide', true)->json('data.rounds.0');
        $this->assertStringContainsString('88', $x['draft']);
        $this->assertSame([['n' => 1, 'label' => 'ما سينفد من المخزون ومتى']], $x['sources']);

        $h->postJson(self::M . '/runs/' . $r->id . '/return', [])->assertStatus(422);
        $body = ['why' => 'اذكر التاريخ'];
        $h->postJson(self::M . '/runs/' . $r->id . '/return', $body, ['Idempotency-Key' => 'r-1'])->assertOk()->assertJsonPath('data.round.state', 'returned');
        $h->postJson(self::M . '/runs/' . $r->id . '/return', $body, ['Idempotency-Key' => 'r-1'])->assertOk()->assertHeader('X-Idempotent-Replay', 'true');
        $this->assertSame(2, AiRun::query()->count());
        Runner::tick();
        $two = AiRun::query()->where('number', 2)->sole();
        $h->postJson(self::M . '/runs/' . $two->id . '/accept')->assertOk()->assertJsonPath('data.round.state', 'accepted');
        $h->postJson(self::M . '/runs/' . $two->id . '/accept')->assertStatus(422);

        $id = $h->postJson(self::M . '/holds', ['scope' => 'deployment', 'deployment' => $d->id, 'why' => 'أراجعه'])->assertCreated()->json('data.hold.id');
        $h->postJson(self::M . '/holds', ['scope' => 'everything', 'why' => 'x'])->assertForbidden();
        $h->postJson(self::M . '/holds', ['scope' => 'deployment', 'deployment' => $d->id])->assertStatus(422);
        $h->getJson(self::M)->assertOk()->assertJsonPath('data.employees.0.hold.why', 'أراجعه');
        $h->postJson(self::M . '/holds/' . $id . '/lift', ['why' => 'انتهيت'])->assertOk();
    }

    public function test_الجوالُ_لا_يصل_شركةً_أخرى_ولا_حسابَ_عميلٍ_ولا_دوراً_بلا_وحدة(): void
    {
        $r = $this->reviewed($d = $this->hired());
        $hold = HoldBook::place($this->boss->fresh(), 'deployment', 'إدارة', null, $d)['hold'];
        $h = $this->phone($this->far());
        $this->assertSame([], $h->getJson(self::M)->assertOk()->json('data.employees'));
        $this->assertSame([], $h->getJson(self::M)->json('data.waiting'));
        $h->getJson(self::M . '/' . $d->id)->assertNotFound();
        $h->getJson(self::M . '/tasks/' . $r->task_id)->assertNotFound();
        $h->postJson(self::M . '/runs/' . $r->id . '/accept')->assertNotFound();
        $h->postJson(self::M . '/holds', ['scope' => 'deployment', 'deployment' => $d->id, 'why' => 'x'])->assertNotFound();
        $h->postJson(self::M . '/holds', ['scope' => 'company', 'company' => (string) $this->alpha->id, 'why' => 'x'])->assertForbidden();
        $h->postJson(self::M . '/holds/' . $hold->id . '/lift', ['why' => 'x'])->assertNotFound();

        $h = $this->phone($this->person('بلا مخزون', [$this->alpha->id], ['stock' => ['v' => 0]] + self::RIGHTS));
        $h->getJson(self::M)->assertForbidden();
        $x = $h->getJson(self::M . '/tasks/' . $r->task_id)->assertOk()->json('data.rounds.0');
        $this->assertSame([null, true, [], false], [$x['draft'], $x['hidden'], $x['sources'], $x['can_decide']]);
        $h->postJson(self::M . '/runs/' . $r->id . '/accept')->assertNotFound();
        $this->assertSame(['review', 1], [$r->fresh()->state, AiHold::query()->whereNull('lifted_at')->count()]);
    }
}
