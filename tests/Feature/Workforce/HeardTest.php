<?php

namespace Tests\Feature\Workforce;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\AlertRule;
use App\Models\Client;
use App\Models\Flow;
use App\Models\FlowRun;
use App\Models\Task;
use App\Support\Ai\Workforce\Heard;
use App\Support\Ai\Workforce\HoldBook;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ops\AlertEngine;
use App\Support\Platform\FlowRunner;

/** (E-012) عملٌ يبدأ من حدثٍ على محرّك المسارات القائم: ما تشابه عملٌ واحد، وما جاء بعده لا يضيع */
class HeardTest extends DigitalCase
{
    private AiDeployment $d;

    private Flow $flow;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lead = $this->person('مسؤول يرى العملاء', [$this->alpha->id]);
        $this->d = $this->hired(['level' => 3, 'cadence' => 'weekly', 'responsible' => (string) $this->lead->id]);
        $this->flow = Flow::create(['name' => 'عميل جديد', 'module' => 'clients', 'event' => 'created', 'actions' => [['type' => 'digital', 'deployment' => $this->d->id, 'text' => 'ما الذي سينفد قريباً؟']], 'enabled' => true, 'created_by' => (string) $this->boss->id]);
        // دورتُه الأسبوعيةُ ليست موضوعَ هذا الاختبار
        AiRun::create(['task_id' => 'x', 'deployment_id' => $this->d->id, 'company_id' => $this->d->company_id, 'number' => 1, 'came_from' => 'self', 'period_key' => 'weekly:' . \App\Support\Platform\BusinessDate::now()->startOfWeek(\Carbon\CarbonInterface::SUNDAY)->toDateString(), 'state' => 'accepted']);
    }

    private function client(string $name, ?string $company = null): Client
    {
        $c = Client::create(['name' => $name, 'company_id' => $company ?? (string) $this->alpha->id]);
        FlowRunner::fire('created', 'clients', $c);

        return $c;
    }

    private function jobs(): int
    {
        return AiRun::query()->where('came_from', 'rule')->count();
    }

    public function test_حدثان_متشابهان_عملٌ_واحد_وما_جاء_بعده_عملٌ_ثانٍ_بعد_حسمه(): void
    {
        $this->client('أ');
        $this->client('ب');
        $this->assertSame(0, Heard::goOver(), 'لم يهدأ بعد');
        $this->travel(6)->minutes();
        $this->assertSame(1, Heard::goOver());
        $this->assertSame([0, 1], [Heard::goOver(), $this->jobs()]);
        $r = AiRun::query()->where('came_from', 'rule')->sole();
        $t = Task::query()->findOrFail($r->task_id);
        $this->assertSame(['ما الذي سينفد قريباً؟', $this->d->id, (string) $this->alpha->id], [$t->title, $t->assignee_deployment_id, (string) $t->company_id]);
        $this->assertStringContainsString('حدثين', (string) $t->description);

        Runner::tick();
        $this->assertSame('review', $r->fresh()->state, (string) $r->fresh()->why);
        $this->client('ج');
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver(), 'مسودته تنتظر، فلا يتراكم فوقها');
        $this->assertTrue(Orders::accept($this->lead->fresh(), $r->fresh())['ok']);
        $this->assertSame([1, 2, 0], [Heard::goOver(), $this->jobs(), Heard::goOver()]);
    }

    /** اسمُ السجلّ لا يُنسخ إلى المهمّة: يقرؤها من لا يرى الوحدة */
    public function test_لا_اسمَ_سجلٍّ_في_المهمة_ولا_سجلَّ_خارج_شركته_أو_رؤية_مسؤوله(): void
    {
        $this->client('سرّ بيتا', (string) $this->beta->id);
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver());
        $this->client('شركة النخيل السريّة');
        $this->travel(6)->minutes();
        $this->setRole($this->lead, ['matrix' => array_diff_key(self::RIGHTS, ['clients' => 1])]);
        $this->assertSame(0, Heard::goOver(), 'مسؤولُه لا يرى العملاء');
        $this->setRole($this->lead, ['matrix' => self::RIGHTS]);
        $this->travel(11)->minutes();
        $this->assertSame(1, Heard::goOver());
        $t = Task::query()->findOrFail(AiRun::query()->where('came_from', 'rule')->sole()->task_id);
        $this->assertStringNotContainsString('النخيل', $t->title . $t->description);
        $this->assertStringContainsString('حدث واحد', (string) $t->description);
    }

    public function test_الموقوفُ_لا_يبدأ_ويُنظر_فيما_سُمع_بعد_رفعه_والقديمُ_ليس_خبراً(): void
    {
        $this->client('أ');
        $h = HoldBook::place($this->owner, 'everything', 'مراجعة')['hold'];
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver());
        HoldBook::lift($this->owner, $h, 'انتهت');
        $this->assertSame(1, Heard::goOver());
        Orders::taskEnded((string) AiRun::query()->where('came_from', 'rule')->sole()->task_id, 'x');
        $this->client('ب');
        $this->travel(3)->days();
        $this->assertSame(0, Heard::goOver());
    }

    /** `flow_runs` لا يُحفظ في النسخة: أرقامُه بعد الاستعادة أصغرُ ممّا نُظر فيه */
    public function test_ما_سُمع_بعد_استعادة_نسخةٍ_لا_يضيع(): void
    {
        $this->client('أ');
        $this->travel(6)->minutes();
        Heard::goOver();
        $r = AiRun::query()->where('came_from', 'rule')->sole();
        Orders::taskEnded($r->task_id, 'x');
        $r->forceFill(['heard_until' => 999_999])->save();
        $this->travel(1)->minutes();
        $this->client('ب');
        $this->travel(6)->minutes();
        $this->assertSame(1, Heard::goOver());
    }

    public function test_من_أُنهي_عملُه_يظهر_تعثّراً_في_سجلّ_المسار(): void
    {
        $this->d->forceFill(['state' => 'retired'])->save();
        $this->client('أ');
        $s = FlowRun::query()->sole();
        $this->assertSame(['failed', false], [$s->status, $s->steps[0]['ok']]);
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver());
    }

    public function test_تنبيهُ_القاعدة_يبدأ_عملاً_ومرّتان_عملٌ_واحد(): void
    {
        $this->flow->update(['event' => 'alert']);
        foreach (['ناقص أ', 'ناقص ب'] as $n) Client::create(['name' => $n, 'company_id' => (string) $this->alpha->id, 'status' => 'محتمل']);
        AlertRule::create(['name' => 'عميل ينتظر', 'mod' => 'clients', 'field' => 'name', 'op' => 'يحتوي', 'val' => 'ناقص', 'status' => 'مفعّلة', 'to_id' => (string) $this->lead->id, 'every' => 7]);
        $got = (new AlertEngine)->daily();
        $this->assertSame([2, 2], [$got['hits'], FlowRun::query()->where('event', 'alert')->count()]);
        (new AlertEngine)->daily();
        $this->travel(6)->minutes();
        $this->assertSame([1, 0], [Heard::goOver(), Heard::goOver()]);
    }

    public function test_بانيه_يقبل_من_مستواه_الثالث_وحدَه_وبلا_قوالب(): void
    {
        $low = $this->hired(['name' => 'منى', 'responsible' => (string) $this->lead->id]);
        $this->actingAs($this->owner)->get('/admin/flows?m=clients')->assertOk()->assertSee('عمل لموظف رقمي')->assertDontSee('منى، ');
        $form = ['name' => 'x', 'm' => 'clients', 'event' => 'created', 'a_digital' => 1];
        foreach ([[$low->id, 'راجع'], [$this->d->id, 'راجع {name}'], [$this->d->id, ''], ['nobody', 'راجع']] as [$who, $text]) {
            $this->post(route('flows.store'), $form + ['a_digital_who' => $who, 'a_digital_text' => $text])->assertSessionHasErrors('a_digital_who');
        }
        $this->post(route('flows.store'), $form + ['a_digital_who' => $this->d->id, 'a_digital_text' => 'راجع'])->assertSessionHasNoErrors();
        $f = Flow::query()->where('name', 'x')->sole();
        $this->assertSame(['digital', $this->d->id, 'راجع'], [$f->actions[0]['type'], $f->actions[0]['deployment'], $f->actions[0]['text']]);
        $c = $this->client('أ');
        foreach (["/admin/flows/{$f->id}/edit", "/admin/flows/{$f->id}/runs", "/admin/flows/{$f->id}/sandbox?rid={$c->id}"] as $url) $this->get($url)->assertOk()->assertSee('موظف رقمي');
    }
}
