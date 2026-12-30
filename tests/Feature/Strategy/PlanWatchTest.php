<?php

namespace Tests\Feature\Strategy;

use App\Models\HubNotification;
use App\Models\Strategy\Plan;
use App\Support\Collaboration\Inbox;
use App\Support\Insights\Strategy\PlanDesk;
use App\Support\Insights\Strategy\PlanPage;
use App\Support\Insights\Strategy\PlanReviewing;
use App\Support\Ops\AlertFindings;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** تنبيهٌ واحد لصاحب الخطة، يُغلق بتسجيل المراجعة، ولا يصل إلى من لا يقرأ الخطة */
class PlanWatchTest extends TestCase
{
    use StrategyFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootStrategy();
    }

    private function mine(): Plan
    {
        $p = $this->drafted();
        PlanDesk::draft($this->writer, $p, fn ($v) => $v->update(['owner_id' => $this->writer->id]));
        PlanDesk::submit($this->writer, $p);
        PlanDesk::decide($this->approver, $p, true, null);

        return $p->refresh();
    }

    private function review(Plan $p, ?string $next): void
    {
        PlanReviewing::take($this->writer, $p, array_map(fn () => 'تأخر الترخيص', PlanReviewing::asks(PlanPage::now($this->writer, $p)['lines'])), null, $next);
    }

    private function open(): int
    {
        return DB::table('alert_instances')->where('domain', 'strategy')->where('status', '!=', 'resolved')->count();
    }

    public function test_موعدُ_المراجعة_تنبيهٌ_واحد_وينتظر_صاحبَها_ثم_يُغلق(): void
    {
        $p = $this->mine();
        $this->review($p, '2026-07-20');
        $this->assertSame(0, $this->open(), 'لا جديدَ منذ المراجعة');
        $this->travelTo('2026-07-15 09:00');
        $this->assertSame([['خطة النمو', '2026-07-20']], array_map(fn ($i) => [$i['title'], $i['due']], $this->waits($this->writer)));
        $this->assertSame([], $this->waits($this->approver));

        $this->travelTo('2026-07-20 08:35');
        $this->artisan('hub:plan-watch')->assertExitCode(0);
        $this->artisan('hub:plan-watch')->assertExitCode(0);
        $n = HubNotification::where('kind', 'alert')->sole();
        $this->assertSame((string) $this->writer->id, (string) $n->user_id);
        $this->assertStringContainsString('حان موعدُ مراجعتها (2026-07-20)', $n->text);
        $this->assertStringNotContainsString('الوصول إلى مئة عميل', $n->text);
        $this->assertSame(['name' => 'plan', 'params' => ['id' => (string) $p->id]], \App\Support\Collaboration\NotificationLink::screen($n));

        $this->review($p, '2026-08-20');
        $this->assertSame(0, $this->open());
        $this->assertSame([], $this->waits($this->writer));
    }

    public function test_تسجيلُ_المراجعة_يُنهي_انتظارَها_في_الحال(): void
    {
        $p = $this->mine();
        $this->review($p, '2026-07-20');
        $this->travelTo('2026-07-15 09:00');
        $waits = fn () => count(array_filter(Inbox::items($this->writer), fn ($i) => $i['kind'] === 'plan'));
        $this->assertSame(1, $waits());
        $this->review($p, '2026-08-20');
        $this->assertSame(0, $waits(), 'بقيت تنتظر حتى انتهت مهلةُ الخبيئة');
    }

    public function test_ما_تأخر_بعد_المراجعة_يُذكر_في_التنبيه_نفسه(): void
    {
        $p = $this->mine();
        $this->review($p, '2026-12-01');
        $this->travelTo('2026-11-02 08:35');   // مضى موعدُ المبادرة، والهدفُ كان متأخراً من قبل
        $this->artisan('hub:plan-watch');
        $this->assertSame([1, 1], [$this->open(), HubNotification::where('kind', 'alert')->count()]);
        $this->assertStringContainsString('تأخر فيها ما لم يكن متأخراً', HubNotification::where('kind', 'alert')->sole()->text);
        $this->travelTo('2026-12-01 08:35');
        $this->artisan('hub:plan-watch');
        $this->assertSame([1, 1], [$this->open(), HubNotification::where('kind', 'alert')->count()], 'الموعدُ والتأخرُ تنبيهٌ واحد');
        PlanDesk::end($this->approver, $p, 'انتهى العام');
        $this->assertSame(0, $this->open());
    }

    public function test_لا_يصل_إلى_من_لا_يقرأ_الخطة_ويُغلق_بإطفاء_القدرة(): void
    {
        $p = $this->mine();
        $this->artisan('hub:plan-watch');
        $this->assertSame(1, $this->open());
        $seen = fn ($u) => AlertFindings::visible(DB::table('alert_instances')->where('domain', 'strategy'), $u)->count();
        $them = $this->reader([$this->company('شركة باء')->id], ['okrs' => ['v' => 1]]);
        $narrow = $this->reader([$this->co->id], ['okrs' => ['v' => 1]], ['scope' => 'proj']);
        $this->assertSame([1, 0, 0, 0], [$seen($this->writer), $seen($them), $seen($narrow), $seen($this->reader([$this->co->id], ['projects' => ['v' => 1]]))]);
        $n = HubNotification::where('kind', 'alert')->sole();
        $this->assertSame([false, true], [\App\Support\Collaboration\NotificationLink::withheld($this->writer, $n), \App\Support\Collaboration\NotificationLink::withheld($them, $n)]);

        $this->on($this->co, false);
        $this->assertSame([], $this->waits($this->writer));
        $this->artisan('hub:plan-watch');
        $this->assertSame(0, $this->open());
        $this->assertSame('in_force', $p->fresh()->state);
    }

    /** @return list<array<string, mixed>> */
    private function waits($u): array
    {
        \Illuminate\Support\Facades\Cache::flush();

        return array_values(array_filter(Inbox::items($u), fn ($i) => $i['kind'] === 'plan'));
    }
}
