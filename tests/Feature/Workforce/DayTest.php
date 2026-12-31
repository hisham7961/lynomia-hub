<?php

namespace Tests\Feature\Workforce;

use App\Models\AiRun;
use App\Models\Task;
use App\Models\User;
use App\Support\Ai\Workforce\Day;
use App\Support\Ai\Workforce\Orders;
use App\Support\Ai\Workforce\Runner;
use App\Support\Ai\Workforce\Staff;
use App\Support\Platform\BusinessDate;
use Illuminate\Support\Carbon;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Mobile\MatchesMobileSpec;

/** المتابعةُ ونهايةُ اليوم والبحث (E-017): كلُّ عددٍ عددُ صفوف القائمة التي يفتحها */
class DayTest extends DigitalCase
{
    use InteractsWithMobileAuth, MatchesMobileSpec;

    /** @return array<string, ?int> */
    private function counts(User $u, ?string $day = null): array
    {
        return array_map(fn (array $l) => $l['count'], Day::of($u, Staff::visible($u), Day::read($day))['lists']);
    }

    /** قُبلت واحدة، وأُعيدت أخرى (فصارت جولتُها الثانيةُ بيده)، وتعذّرت ثالثة، ورابعةٌ تنتظر دورها متأخّرةً، وخامسةٌ تُستحق غداً */
    private function mixed(): \App\Models\AiDeployment
    {
        $d = $this->hired(['level' => 3, 'cadence' => 'daily']);
        $a = $this->reviewed($d);
        $this->assertTrue(Orders::accept($this->lead, $a)['ok']);
        $b = $this->reviewed($d);
        $this->assertTrue(Orders::giveBack($this->lead, $b, 'أعد الترتيب')['ok']);
        $c = $this->given($d, 'ما الذي تعذّر؟');
        AiRun::query()->where('task_id', $c->id)->sole()->forceFill(['state' => 'blocked', 'why' => 'لا مصدر'])->save();
        $late = $this->given($d, 'رفوف الفرع الشمالي');
        Task::query()->whereKey($late->id)->update(['due' => '2026-12-20']);
        $next = $this->given($d, 'رفوف الفرع الجنوبي');
        Task::query()->whereKey($next->id)->update(['due' => '2027-01-01']);

        return $d;
    }

    public function test_كلُّ_عددٍ_عددُ_صفوف_قائمته_في_الشاشة(): void
    {
        $d = $this->mixed();
        $this->assertSame(['working' => 3, 'waits' => 1, 'late' => 1, 'rounds' => 1, 'due' => 1, 'accepted' => 1, 'returned' => 1, 'failed' => 1], $this->counts($this->lead));
        $page = (string) $this->actingAs($this->lead)->get('/ai/workforce')->assertOk()->getContent();
        foreach (Day::LISTS as $k => $label) {
            $this->assertSame(1, preg_match('/<a href="([^"]*list=' . $k . '[^"]*)"[^>]*>' . $label . ' <b>(\d+)<\/b>/u', $page, $m), $k);
            $rows = $this->get(html_entity_decode($m[1]))->assertOk()->viewData('listRows');
            $this->assertCount((int) $m[2], $rows, $k);
        }
        // والعددُ على بطاقته يفتح ما ينتظر منه هو وحدَه
        $this->assertSame(1, preg_match('/href="([^"]*list=waits[^"]*who=[^"]*)"[^>]*>ينتظر إنساناً: (\d+)</u', $page, $m));
        $this->assertCount((int) $m[2], $this->get(html_entity_decode($m[1]))->assertOk()->assertSee('ما الذي تعذّر؟')->viewData('listRows'));
        $this->assertSame($d->name, $this->get(html_entity_decode($m[1]))->viewData('listOf'));
        $this->get('/ai/workforce?list[]=x&day[]=1&q[]=2&who[]=3')->assertOk();
        $this->get('/ai/workforce?list=nothing&day=2026-02-31&q=%25')->assertOk();
    }

    public function test_يومٌ_مضى_بتوقيت_المنشأة_ولا_يُقال_ما_كان_مفتوحاً_فيه(): void
    {
        $d = $this->hired();
        $this->assertTrue(Orders::accept($this->lead, $r = $this->reviewed($d))['ok']);
        $edge = Carbon::parse('2026-12-29 23:59:00', BusinessDate::tz());
        AiRun::query()->whereKey($r->id)->update(['decided_at' => $edge->copy()->setTimezone(config('app.timezone'))]);
        $this->assertSame(['accepted' => 1, 'returned' => 0, 'failed' => 0], $this->counts($this->lead, '2026-12-29'));
        $this->assertSame(['accepted' => 0, 'returned' => 0, 'failed' => 0], $this->counts($this->lead, '2026-12-30'));
        $this->assertSame(BusinessDate::today(), Day::read('2099-01-01'));
        $this->actingAs($this->lead)->get('/ai/workforce?day=2026-12-29')->assertOk()->assertSee('يوم 2026-12-29')->assertSee('ما كان مفتوحاً في يوم مضى لا يُحفظ')->assertDontSee('list=working', false);
    }

    public function test_دورةُ_الأسبوع_تُقال_يومَ_السبت_وحدَه_والموقوفُ_لا_يبدأ(): void
    {
        $d = $this->hired(['level' => 3, 'cadence' => 'weekly']);
        $this->assertSame(0, $this->counts($this->lead)['rounds']);   // الخميس
        $this->travelTo(Carbon::parse('2027-01-02 09:00', BusinessDate::tz()));
        $this->assertSame(1, $this->counts($this->lead)['rounds']);
        \App\Support\Ai\Workforce\HoldBook::place($this->lead, 'deployment', 'أراجع', null, $d);
        $this->assertSame(0, $this->counts($this->lead)['rounds']);
    }

    public function test_ما_لا_يراه_القارئُ_لا_عددَ_له_ولا_يُبحث_فيه(): void
    {
        $this->mixed();
        $far = $this->person('مدير بيتا', [$this->beta->id], self::RIGHTS, ['aiAdmin' => 1, 'aiView' => 1]);
        $this->assertSame([0], array_values(array_unique($this->counts($far))));
        $find = fn (User $u, string $q) => Day::search($u, Staff::visible($u), $q);
        $this->assertSame([[], []], [$find($far, 'رفوف')['work'], $find($far, 'سعد')['people']]);
        $this->assertCount(2, $find($this->lead, 'رُفوف الفرع')['work']);
        $this->assertCount(1, $find($this->lead, 'الشمالى')['work']);
        $this->assertNull($find($this->lead, ' '));

        // بلا وحدة المهام: الجولاتُ تُعدّ بلا عنوان، ولا يُعرف منها متأخّرٌ ولا يُبحث فيها
        $blind = $this->person('مطّلع بلا مهام', [$this->alpha->id], ['tasks' => ['v' => 0]] + self::RIGHTS, ['aiView' => 1]);
        $this->assertSame([3, null, null], [$this->counts($blind)['working'], $this->counts($blind)['late'], $this->counts($blind)['due']]);
        $this->assertSame([null], array_values(array_unique(array_column(Day::of($blind, Staff::visible($blind), Day::read(null))['lists']['working']['rows'], 'title'))));
        $this->assertSame([], $find($blind, 'رفوف')['work']);
        $this->actingAs($blind)->get('/ai/workforce?list=working&q=رفوف')->assertOk()->assertDontSee('الفرع الشمالي')->assertSee('مهمة لا تراها');
    }

    public function test_حقولُ_المهمّة_المحجوبةُ_لا_تُستنتج_من_هنا(): void
    {
        $this->mixed();
        foreach (['due', 'title', 'assigneeId'] as $f) {
            $u = $this->person('قارئ ' . $f, [$this->alpha->id], self::RIGHTS, ['aiView' => 1]);
            $this->setRole($u, ['field_rules' => ['tasks' => [$f => 'hide']]]);
            $lists = Day::of($u, Staff::visible($u), Day::read(null))['lists'];
            if ($f === 'due') $this->assertSame([null, null, []], [$lists['late']['count'], $lists['due']['count'], $lists['late']['rows']]);
            if ($f === 'assigneeId') $this->assertSame([null, null], [$lists['late']['count'], $lists['due']['count']]);
            if ($f !== 'due') {
                $this->assertSame([null], array_values(array_unique(array_column($lists['working']['rows'], 'title'))), $f);
                $this->assertSame([], Day::search($u, Staff::visible($u), 'رفوف')['work'], $f);
                $this->actingAs($u)->get('/ai/workforce?list=working')->assertOk()->assertDontSee('الفرع الشمالي');
            }
        }
    }

    public function test_الجوالُ_يقرأ_اليومَ_ويبحث(): void
    {
        $this->mixed();
        $h = $this->bearer($this->mobileLogin($this->lead)['access_token']);
        $r = $this->assertMatchesSpec('mobile.ops.workforce.day', $this->getJson('/api/mobile/v1/ops/workforce/day?q=' . urlencode('رفوف'), $h)->assertOk());
        foreach ($r->json('data.lists') as $k => $l) $this->assertCount($l['count'], $l['rows'], $k);
        $this->assertCount(2, $r->json('data.found.work'));
    }
}
