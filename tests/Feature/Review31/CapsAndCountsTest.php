<?php

namespace Tests\Feature\Review31;

use App\Models\AiBudget;
use App\Models\AiRun;
use App\Models\AiUsageEvent;
use App\Models\Task;
use App\Support\Ai\Workforce\Day;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use App\Support\Platform\BusinessDate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Workforce\DigitalCase;

/** مراجعة 6أ: السقوف والأعداد */
class CapsAndCountsTest extends DigitalCase
{
    /** «سقفٌ لهذه المهمّة وحدَها عبر جولاتها كلِّها»: ما أُنفق قبل وضعه يُحسب، كما في محفظة الجولة والشهر */
    public function test_سقفُ_المهمة_يحسب_ما_أُنفق_عليها_قبله(): void
    {
        $r = $this->reviewed($d = $this->hired());
        AiUsageEvent::query()->where('run_id', $r->id)->update(['cost_micro' => 900_000]);
        $this->assertTrue(Orders::take($this->lead, $r->task_id)['ok']);
        // دفع عليها 0.9 دولار، ويقول الآن: لا تتجاوز نصف دولار
        $this->assertTrue(Orders::place($this->lead, $d, ['task' => $r->task_id, 'cap' => '0.5'])['ok']);
        $this->sent = [];
        Runner::tick();
        $this->assertSame([], $this->sent, 'نودي النموذجُ والمهمّةُ فوق سقفها');
    }

    /** سقفٌ عُطّل من قبل: من يكتب سقفاً جديداً يُقال له «تمّ» ولا يحكم شيئاً */
    public function test_سقفٌ_كُتب_على_مهمّةٍ_عُطّل_سقفُها_القديم_يحكم(): void
    {
        $d = $this->hired();
        $t = Orders::place($this->lead, $d, ['title' => 'أ', 'cap' => '0.5'])['task'];
        AiBudget::query()->where('scope_type', 'order')->update(['enabled' => false]);
        $this->assertTrue(Orders::take($this->lead, (string) $t->id)['ok']);
        $this->assertTrue(Orders::place($this->lead, $d, ['task' => (string) $t->id, 'cap' => '0.0001'])['ok']);
        Runner::tick();
        $this->assertSame([], $this->sent);
    }

    /** سقفُ المهمّة ينشأ الآن وحدَه وباسم الموظف: من يقرأ كلفةَ شركته وحدَها لا يقرأ أسماءَ شركةٍ أخرى */
    public function test_شاشةُ_الميزانيات_لا_تقول_أسماءَ_موظفي_شركةٍ_أخرى(): void
    {
        $t = Orders::place($this->lead, $this->hired(['name' => 'زهير-ألفا']), ['title' => 'أ', 'cap' => '0.5'])['task'];
        $far = $this->person('مراقب بيتا', [$this->beta->id], self::RIGHTS, ['aiView' => 1, 'monitor' => 1]);
        $page = $this->actingAs($far)->get(route('ai.budgets.index'))->assertOk();
        $page->assertDontSee('زهير-ألفا');
        $page->assertDontSee((string) $t->id);
    }

    /** استُنفدت مرّاتُ تعثّر المزوّد: ما له موعدٌ يُنتظر موعدُه مع ذلك، فلا يُكتب «يُعاد السؤال غداً» إلا على ما يُعاد */
    public function test_ما_لن_يُعاد_لا_يُقال_إنه_يُعاد(): void
    {
        $b = AiBudget::create(['key' => 'g', 'label' => 'يوم', 'scope_type' => 'global', 'period' => 'daily', 'limit_micro' => 1_000_000, 'enforce' => true, 'enabled' => true]);
        \App\Support\Ai\Governance\AiBudgets::periodRow($b)->forceFill(['spent_micro' => 999_999])->save();
        $t = $this->given($this->hired());
        AiRun::query()->where('task_id', $t->id)->update(['rests' => Runner::MAX_RESTS]);
        Runner::tick();
        $r = $this->run1($t);
        $this->assertSame([true, true], [$r->state === 'queued' && $r->not_before?->isFuture(), str_contains((string) $r->why, 'ويُعاد السؤال')], (string) $r->why);
    }

    /** ستّةُ أيامٍ من ميزانيةٍ يوميةٍ ممتلئة: لكلِّ يومٍ موعدُه، فلا تُحسب عطلاً في المزوّد */
    public function test_انتظارُ_السقف_لا_يستهلك_مرّات_تعثّر_المزود(): void
    {
        AiBudget::create(['key' => 'g', 'label' => 'يوم', 'scope_type' => 'global', 'period' => 'daily', 'limit_micro' => 1_000_000, 'enforce' => true, 'enabled' => true]);
        $t = $this->given($this->hired());
        for ($i = 0; $i < 8; $i++) {
            \App\Support\Ai\Governance\AiBudgets::periodRow(AiBudget::query()->where('key', 'g')->sole())->forceFill(['spent_micro' => 999_999])->save();
            Runner::tick();
            $this->assertSame('queued', $this->run1($t)->state, "اليوم $i: " . $this->run1($t)->why);
            $this->travel(1)->days();
        }
    }

    /** لا يرى المهامَّ أصلاً: «تأخرت 0» قولٌ لا يعرفه */
    public function test_من_لا_يرى_المهام_لا_يُقال_له_صفرٌ_متأخّر(): void
    {
        $t = $this->given($this->hired());
        Task::query()->whereKey($t->id)->update(['due' => '2026-12-20']);
        $u = $this->person('مطّلع', [$this->alpha->id], ['tasks' => ['v' => 0]] + self::RIGHTS, ['aiView' => 1]);
        $l = Day::of($u, Staff::visible($u), Day::read(null))['lists'];
        $this->assertSame([null, null], [$l['late']['count'], $l['due']['count']]);
    }

    /** مسودةُ دورته تنتظر، فلا تبدأ فوقها أخرى: والشاشةُ تقول إنها تبدأ غداً */
    public function test_دوراتُ_الغد_هي_ما_يبدأ_غداً(): void
    {
        $d = $this->hired(['level' => 3, 'cadence' => 'daily']);
        Runner::tick();
        $this->assertSame('review', AiRun::query()->where('deployment_id', $d->id)->where('came_from', 'self')->sole()->state);
        $said = Day::of($this->lead, Staff::visible($this->lead), Day::read(null))['lists']['rounds']['count'];
        $this->travelTo(Carbon::parse('2027-01-01 09:00', BusinessDate::tz()));
        $this->assertSame(Runner::startDue(), $said);
    }

    /** سقفُ مهمّةٍ واحدة ليس «ميزانيّةً موضوعة»: الإعدادُ السريع ما زال يقترح السقفَ العامّ */
    public function test_سقفُ_مهمةٍ_لا_يُسقط_السقفَ_العامَّ_من_الإعداد_السريع(): void
    {
        AiBudget::query()->delete();
        $this->assertNotNull(\App\Support\Ai\Center\AiQuickSetup::plan()['budget']);
        $this->assertTrue(Orders::place($this->lead, $this->hired(), ['title' => 'أ', 'cap' => '0.5'])['ok']);
        $this->assertNotNull(\App\Support\Ai\Center\AiQuickSetup::plan()['budget'], 'لا سقفَ عامّ، ولا يُقترح');
    }

    /** معلومُ العدد: كلُّ نداءٍ يقرأ ما يعنيه من السقوف، لا سقوفَ كلِّ المهامّ السابقة */
    public function test_النداءُ_لا_يقرأ_سقوفَ_مهامَّ_لا_تعنيه(): void
    {
        for ($i = 0; $i < 30; $i++) AiBudget::create(['key' => "order-$i", 'label' => 'x', 'scope_type' => 'order', 'scope_id' => (string) \Illuminate\Support\Str::uuid(), 'period' => 'total', 'limit_micro' => 1, 'enforce' => true, 'enabled' => true]);
        $read = 0;
        AiBudget::retrieved(function () use (&$read) { $read++; });
        \App\Support\Ai\Governance\AiBudgets::governing(['order_id' => 'none']);
        $this->assertSame(0, $read);
    }
}
