<?php

namespace Tests\Feature\Workforce;

use App\Models\AiPlan;
use App\Models\AiPlanStep;
use App\Models\AiRunStep;
use App\Models\AiUsageEvent;
use App\Models\Project;
use App\Models\Task;
use App\Support\Ai\Ask\Tools\AskToolRegistry;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Plans;
use App\Support\Ai\Workforce\Playbooks;
use App\Support\Ai\Workforce\Roles;
use App\Support\Ai\Workforce\Runner;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Mobile\MatchesMobileSpec;

/** (C-060) طلبٌ واحدٌ يصير خطةً من كتيّب: القواعدُ أوّلاً، والنموذجُ يختار مفتاحاً لا غير، ولا خطوةَ قبل إنسان */
class PlanTest extends DigitalCase
{
    use InteractsWithMobileAuth, MatchesMobileSpec;

    private function asked(string $request = 'ماذا سينفد من المخزون قريباً؟'): AiPlan
    {
        $r = Plans::propose($this->lead, (string) $this->alpha->id, $request);
        $this->assertTrue($r['ok'], (string) ($r['why'] ?? ''));

        return $r['plan'];
    }

    public function test_كلُّ_كتيّبٍ_خطواتُه_بأدواتٍ_قائمةٍ_لها_اسم(): void
    {
        foreach (Playbooks::all() as $key => $b) {
            $this->assertTrue($b['steps'] !== [] || filled($b['lacks'] ?? null), $key);
            foreach (Playbooks::steps($key) as $i => $s) {
                $this->assertTrue(AskToolRegistry::current()->has($s['skill']), $key . ' ' . $s['skill']);
                $this->assertArrayHasKey($s['skill'], Roles::skills());
                if ($i === 0) $this->assertFalse($s['optional'], "$key: أوّلُ خطوةٍ لا تُترك");
            }
        }
    }

    public function test_القواعدُ_تقرأ_الطلب_بصيغه_وتسأل_حين_يتساوى(): void
    {
        foreach (['راجع نهاية الشهر من فضلك' => 'month_of_finance', 'هل عندنا نقصُ السيولةِ قريباً' => 'pressure_on_cash', 'ابدأ بتحصيل الذمم' => 'collecting', 'والمخزون؟' => 'reorder', 'لماذا تراجعت المبيعات؟' => 'sales_moved',
            'Why did sales fall?' => 'sales_moved', 'راجع هذا العقد' => 'contract', 'أعدّ ملخصاً عن الطقس' => null, 'أعتقد أن الأمور جيدة' => null] as $said => $key) $this->assertSame($key, Playbooks::read($said)['playbook'], $said);
        $both = Playbooks::read('المخزون ثم مصاريف');
        $this->assertNull($both['playbook']);
        $this->assertEqualsCanonicalizing(['reorder', 'dear_month'], $both['among']);
        $this->assertSame(['الدفع', 'مراسلة من هم خارج المنشأة'], Playbooks::read('حصّل الذمم ثم ادفع للمورد وأرسل له')['never']);
    }

    public function test_طلبٌ_واحدٌ_يصير_مهامَّ_وصفّاً_في_الدفتر(): void
    {
        $d = $this->hired();
        $p = $this->asked();
        $this->assertSame('reorder', $p->playbook);
        $x = Plans::show($this->lead, $p);
        $this->assertSame([$d->name, null, null], array_column($x['steps'], 'name'));
        $this->assertTrue($x['can']['give']);
        $this->assertSame(0, Task::query()->count());

        $this->assertTrue(Plans::give($this->lead, $p, $x['seal'])['ok']);
        $this->assertSame([1, 2, 3], AiPlanStep::query()->where('plan_id', $p->id)->orderBy('position')->pluck('position')->all());
        $t = Task::query()->sole();
        $this->assertStringContainsString('ماذا سينفد من المخزون قريباً؟', (string) $t->description);
        Runner::tick();
        $this->assertSame('review', $this->run1($t)->state);
        $this->assertSame([['hub_stock_cover', 'read'], [null, 'think']], AiRunStep::query()->orderBy('position')->get()->map(fn ($s) => [$s->skill, $s->kind])->all());
        $e = AiUsageEvent::query()->sole();
        $this->assertSame(['workforce', (string) $t->id, $d->id], [$e->feature, (string) $e->order_id, (string) $e->deployment_id]);
        $this->assertFalse(Plans::give($this->lead, $p->fresh(), $x['seal'])['ok']);   // مرّةً واحدة
        $this->assertStringContainsString('88', (string) Plans::show($this->lead, $p->fresh())['steps'][0]['round']['draft']);
    }

    public function test_خطوةُ_الخطة_تبدأ_بمهارتها_وحدَها(): void
    {
        $this->hired(['role' => 'sales_follower', 'skills' => ['hub_customers_stopped', 'hub_sales_change'], 'name' => 'منى']);
        $p = $this->asked('لماذا تراجعت المبيعات؟');
        $this->assertTrue(Plans::give($this->lead, $p, Plans::show($this->lead, $p)['seal'])['ok']);
        Runner::tick();
        // دورُه يبدأ بقراءتين؛ وخطوتُه بواحدة
        foreach (Task::query()->orderBy('created_at')->get() as $t) $this->assertSame(1, AiRunStep::query()->where('run_id', $this->run1($t)->id)->where('kind', 'read')->count(), $t->title);
    }

    public function test_النموذجُ_يختار_كتيّباً_قائماً_لا_غير_ومرّةً_واحدة(): void
    {
        $this->hired();
        $p = $this->asked('الرفوف تكاد تفرغ');
        $this->assertNull($p->playbook);
        $this->replies = [['playbook' => ['reorder']], ['playbook' => ['pay_everybody']]];
        $this->assertTrue(Plans::askModel($this->lead, $p)['ok']);
        $this->assertSame(['reorder', 'model'], [$p->fresh()->playbook, $p->fresh()->chosen_by]);
        $e = AiUsageEvent::query()->sole();
        $this->assertSame(['workforce', $p->id, (string) $this->alpha->id], [$e->feature, $e->correlation, (string) $e->company_id]);
        $this->assertSame(0, Task::query()->count());

        $q = $this->asked('الأرفف خالية تماماً');
        $this->assertFalse(Plans::askModel($this->lead, $q)['ok']);
        $this->assertNull($q->fresh()->playbook);
        $this->assertFalse(Plans::askModel($this->lead, $q->fresh())['ok']);
        $this->assertCount(2, $this->sent);
    }

    public function test_ما_تعرفه_القواعدُ_لا_يُدفع_لنموذجٍ_فيه_ومن_لا_ذكاءَ_له_لا_يُنفق(): void
    {
        $this->hired();
        $this->assertNotNull(Plans::cannotAskModel($this->lead, $this->asked()));
        $p = $this->asked('الرفوف تكاد تفرغ');
        $this->setRole($this->lead, ['flags' => []]);
        $this->assertFalse(Plans::askModel($this->lead->fresh(), $p)['ok']);
        $this->assertSame([], $this->sent);
    }

    public function test_لا_يُسنَد_غيرُ_ما_رآه(): void
    {
        $a = $this->hired();
        $p = $this->asked();
        $seal = Plans::show($this->lead, $p)['seal'];
        $this->hired(['name' => 'ناصر']);
        $this->assertTrue(HoldBook::place($this->lead, 'deployment', 'مراجعة', null, $a)['ok']);
        $r = Plans::give($this->lead, $p, $seal);
        $this->assertTrue($r['changed'] ?? false);
        $this->assertSame(0, Task::query()->count());
        $this->assertTrue(Plans::give($this->lead, $p, Plans::show($this->lead, $p)['seal'])['ok']);
    }

    public function test_خطوةٌ_لازمةٌ_بلا_صاحبٍ_توقف_الخطة_وتقول_ما_ينقص(): void
    {
        $this->hired();
        foreach (['راجع نهاية الشهر' => 'الربح والخسارة', 'راجع هذا العقد' => 'قراءة العقود'] as $said => $lacks) {
            $x = Plans::show($this->lead, $this->asked($said));
            $this->assertFalse($x['can']['give'], $said);
            $this->assertNull($x['seal']);
            $this->assertStringContainsString($lacks, $x['why_not']);
        }
    }

    public function test_من_ليس_له_أن_يُسند_لا_يخطّط_ولا_يرى_خطةَ_غيره(): void
    {
        $this->hired();
        $p = $this->asked();
        $other = $this->person('زميل', [$this->alpha->id]);
        $away = $this->person('مدير شركة أخرى', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1]);
        $this->assertFalse(Plans::propose($other, (string) $this->alpha->id, 'المخزون')['ok']);
        $this->assertNull(Plans::find($other, $p->id));
        $this->assertNull(Plans::find($away, $p->id));
        // المديرُ يراها ولا يُسندها باسم غيره
        $this->assertNotNull(Plans::find($this->boss, $p->id));
        $this->assertFalse(Plans::show($this->boss, $p)['can']['give']);
        $this->assertFalse(Plans::give($this->boss, $p, Plans::show($this->lead, $p)['seal'])['ok']);
        $seal = Plans::show($this->lead, $p)['seal'];
        $this->setRole($this->lead, ['field_rules' => ['tasks' => ['assigneeId' => 'ro']]]);
        $this->assertFalse(Plans::give($this->lead->fresh(), $p, $seal)['ok']);
        $this->assertSame(0, Task::query()->count());
    }

    public function test_الشاشة_من_الطلب_إلى_الإسناد(): void
    {
        $this->hired();
        $project = Project::create(['name' => 'تشغيل', 'company_id' => $this->alpha->id, 'status' => 'نشط']);
        $this->actingAs($this->lead)->get(route('ai.workforce'))->assertOk()->assertSee('اطلب عملاً كاملاً');
        $this->post(route('ai.workforce.plans.ask'), ['company' => $this->alpha->id, 'request' => 'ماذا سينفد من المخزون؟'])->assertRedirect()->assertSessionHas('ok');
        $p = AiPlan::query()->sole();
        $page = $this->get(route('ai.workforce.plans.show', $p->id))->assertOk()->assertSee('أسند الخطوات')->assertSee('تمضي الخطة بلاها');
        preg_match('/name="seal" value="([0-9a-f]{64})"/', (string) $page->getContent(), $m);
        $this->post(route('ai.workforce.plans.give', $p->id), ['seal' => $m[1], 'project' => $project->id])->assertSessionHas('ok');
        $this->get(route('ai.workforce.plans.show', $p->id))->assertOk()->assertSee('قُبل 0 من 1')->assertDontSee('أسند الخطوات');
        $this->actingAs($this->person('زميل', [$this->alpha->id]))->get(route('ai.workforce.plans.show', $p->id))->assertForbidden();
    }

    public function test_الجوالُ_يطلب_ويختار_ويُسند_كالشاشة(): void
    {
        $m = '/api/mobile/v1/ops/workforce';
        $this->hired();
        $project = Project::create(['name' => 'تشغيل', 'company_id' => $this->alpha->id, 'status' => 'نشط']);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($this->lead)['access_token']));
        $h->postJson("$m/plans", ['company' => (string) $this->beta->id, 'request' => 'المخزون'])->assertForbidden();
        $this->assertMatchesSpec('mobile.ops.workforce.plans.ask', $r = $h->postJson("$m/plans", ['company' => (string) $this->alpha->id, 'request' => 'الرفوف تكاد تفرغ'])->assertCreated());
        $id = $r->json('data.plan.id');
        $this->assertNull($r->json('data.plan.seal'));
        $h->postJson("$m/plans/$id/playbook", ['playbook' => 'contract'])->assertStatus(422);
        $r = $h->postJson("$m/plans/$id/playbook", ['playbook' => 'reorder'])->assertOk();
        $h->postJson("$m/plans/$id/give", ['seal' => str_repeat('0', 64), 'project' => $project->id])->assertStatus(409);
        $this->assertMatchesSpec('mobile.ops.workforce.plans.do', $h->postJson("$m/plans/$id/give", ['seal' => $r->json('data.plan.seal'), 'project' => $project->id])->assertOk());
        Runner::tick();
        $this->assertMatchesSpec('mobile.ops.workforce.plans.show', $h->getJson("$m/plans/$id")->assertOk()->assertJsonPath('data.plan.steps.0.round.state', 'review'));
        $this->assertMatchesSpec('mobile.ops.workforce', $h->getJson($m)->assertOk()->assertJsonPath('data.plans.0.id', $id));
        $h->postJson("$m/plans/$id/drop")->assertStatus(422);
        $b = $this->withHeaders($this->bearer($this->mobileLogin($this->boss)['access_token']));
        $b->getJson("$m/plans/$id")->assertOk();
        $b->postJson("$m/plans/$id/drop")->assertForbidden();
    }
}
