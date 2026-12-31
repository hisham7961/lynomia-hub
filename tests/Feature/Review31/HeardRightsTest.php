<?php

namespace Tests\Feature\Review31;

use App\Models\AiDeployment;
use App\Models\AiRun;
use App\Models\Client;
use App\Models\Flow;
use App\Models\Task;
use App\Support\Ai\Workforce\Heard;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\FlowRunner;
use Tests\Feature\Workforce\DigitalCase;

/** مراجعة 6أ: عملٌ يبدأ من حدث */
class HeardRightsTest extends DigitalCase
{
    private AiDeployment $d;

    protected function setUp(): void
    {
        parent::setUp();
        $this->d = $this->starter('سعد');
    }

    private function starter(string $name): AiDeployment
    {
        $d = $this->hired(['name' => $name, 'level' => 3, 'cadence' => 'weekly']);
        AiRun::create(['task_id' => 'x' . $name, 'deployment_id' => $d->id, 'company_id' => $d->company_id, 'number' => 1, 'came_from' => 'self', 'period_key' => 'weekly:' . BusinessDate::now()->startOfWeek(\Carbon\CarbonInterface::SUNDAY)->toDateString(), 'state' => 'accepted']);

        return $d;
    }

    private function flow(array $x = []): Flow
    {
        return Flow::create($x + ['name' => 'مسار', 'module' => 'clients', 'event' => 'created', 'actions' => [['type' => 'digital', 'deployment' => $this->d->id, 'text' => 'ما الذي سينفد؟']], 'enabled' => true, 'created_by' => (string) $this->boss->id]);
    }

    private function client(array $x = []): void
    {
        FlowRunner::fire('created', 'clients', Client::create($x + ['name' => 'أ', 'company_id' => (string) $this->alpha->id]));
    }

    /** وثيقةُ الدفعة: «وبحقِّ من كتب قاعدةَ الأتمتة ساعةَ تنطلق» */
    public function test_من_كتب_المسار_وفقد_حقَّه_لا_يبدأ_مسارُه_عملاً(): void
    {
        $this->flow(['created_by' => (string) $this->boss->id]);
        $this->boss->forceFill(['status' => 'موقوف', 'companies' => [$this->beta->id]])->save();
        $this->setRole($this->boss, ['flags' => []]);
        $this->client();
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver(), 'كاتبُ المسار موقوفٌ وبلا حقّ');
    }

    /** قبولُ المسودة يُكمل مهمّتَها، فيسمعه المسارُ نفسُه ويبدأ عملاً مدفوعاً ثانياً، ثم ثالثاً… */
    public function test_قبولُ_ناتجه_لا_يبدأ_عملاً_جديداً_من_المسار_نفسه(): void
    {
        $this->flow(['module' => 'tasks', 'event' => 'status', 'status_to' => 'مكتملة']);
        $t = Task::create(['title' => 'مهمة إنسان', 'company_id' => (string) $this->alpha->id, 'status' => 'مكتملة']);
        FlowRunner::fire('status', 'tasks', $t, 'مكتملة');
        $this->travel(6)->minutes();
        $this->assertSame(1, Heard::goOver());
        Runner::tick();
        $r = AiRun::query()->where('came_from', 'rule')->sole();
        $this->assertSame('review', $r->state, (string) $r->why);
        $this->assertTrue(Orders::accept($this->lead->fresh(), $r)['ok']);
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver(), 'سمع نفسَه');
    }

    /** المسارُ يشترط قيمةَ حقلٍ حُجب عن المسؤول: بدءُ العمل وعددُ أحداثه يقولان له القيمة */
    public function test_شرطٌ_على_حقلٍ_محجوبٍ_عن_المسؤول_لا_يبلغه(): void
    {
        $key = (string) (hub_status_field('clients')['key'] ?? '');
        $this->flow(['cond_field' => $key, 'cond_op' => 'eq', 'cond_value' => 'محتمل']);
        $this->setRole($this->lead, ['field_rules' => ['clients' => [$key => 'hide']]]);
        $this->client([(string) hub_status_field('clients')['col'] => 'محتمل']);
        $this->assertSame(1, \App\Models\FlowRun::query()->count(), 'المسار لم ينطلق أصلاً');
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver());
    }

    /** قاعدةُ التنبيه تقارن حقلاً حُجب عنه: بدءُ العمل يقول له ما في الحقل */
    public function test_تنبيهٌ_يقارن_حقلاً_محجوباً_عن_المسؤول_لا_يبلغه(): void
    {
        $this->flow(['event' => 'alert']);
        $key = (string) (hub_status_field('clients')['key'] ?? '');
        Client::create(['name' => 'أ', 'company_id' => (string) $this->alpha->id, (string) hub_status_field('clients')['col'] => 'محتمل']);
        \App\Models\AlertRule::create(['name' => 'ق', 'mod' => 'clients', 'field' => $key, 'op' => 'يحتوي', 'val' => 'محتمل', 'status' => 'مفعّلة', 'to_id' => (string) $this->boss->id, 'every' => 7]);
        (new \App\Support\Ops\AlertEngine)->daily();
        $this->assertSame(1, \App\Models\FlowRun::query()->count());
        $this->travel(6)->minutes();
        $this->setRole($this->lead, ['field_rules' => ['clients' => [$key => 'hide']]]);
        $this->assertSame(0, Heard::goOver());
        $this->setRole($this->lead, ['field_rules' => []]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->assertSame(1, Heard::goOver());   // والحجبُ وحدَه هو ما منعه
    }

    /** «تشغيلٌ سبق إضافةَ الإجراء ليس منه»: لكن ما سُمع لموظفٍ يُحسب لمن وُضع مكانَه بعدُ */
    public function test_ما_سُمع_لغيره_قبل_تعديل_المسار_ليس_له(): void
    {
        $f = $this->flow();
        $this->client();
        $new = $this->starter('منى');
        $f->update(['actions' => [['type' => 'digital', 'deployment' => $new->id, 'text' => 'اكتب شيئاً آخر']]]);
        $this->travel(6)->minutes();
        $this->assertSame(0, Heard::goOver());
    }
}
