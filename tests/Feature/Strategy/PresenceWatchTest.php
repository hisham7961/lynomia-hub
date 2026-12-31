<?php

namespace Tests\Feature\Strategy;

use App\Models\AlertRule;
use App\Models\Strategy\PresenceCheck;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Strategy\Presence\PresenceWatch;
use App\Support\Insights\Strategy\Presence\SiteReading;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Ops\Uptime;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** انقطاعٌ واحدٌ خبرٌ واحد من قراءات المراقب القائم. وما لم يُفحص ليس متوقفاً ولا يعمل */
class PresenceWatchTest extends TestCase
{
    use PresenceFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPresence();
    }

    private function told(): int
    {
        return DB::table('notifications_hub')->where('user_id', $this->keeper->id)->count();
    }

    public function test_انقطاعٌ_واحدٌ_خبرٌ_واحد_ويُغلق_حين_يعود(): void
    {
        $this->goes($this->site, '2026-07-02 10:00', true);
        $this->assertSame([[], 'up'], [$this->spans(), $this->shown($this->site)['state']]);
        // إخفاقان تعثّرٌ لا انقطاع
        $this->read($this->site, '2026-07-02 10:05', false);
        $this->read($this->site, '2026-07-02 10:10', false);
        $this->look('2026-07-02 10:11');
        $this->assertSame([[], 'shaky'], [$this->spans(), $this->shown($this->site)['state']]);
        $this->read($this->site, '2026-07-02 10:15', false);
        $this->look('2026-07-02 10:16');
        $this->assertSame([[['down', '07-02 10:05', null]], ['موقعُ «متجر الشركة» لا يُجيب'], 1], [$this->spans(), $this->alerts(), $this->told()]);
        $a = DB::table('alert_instances')->where('dedup_key', 'presence:check:' . PresenceCheck::sole()->id)->sole();
        $this->assertSame(['لم يردّ في المهلة. بدأ اليوم 10:05.', 'high', 'websites', $this->site->id, (string) $this->co->id], [$a->body, $a->severity, $a->module, $a->record_id, $a->company_id]);
        $this->assertSame(['name' => 'presence', 'params' => ['company' => (string) $this->co->id]], NotificationLink::screenOf((string) $a->link));
        // يبقى متوقفاً: لا خبرَ ثانٍ
        $this->goes($this->site, '2026-07-02 11:00', false);
        $this->goes($this->site, '2026-07-02 18:00', false);
        $this->assertSame([1, 1, 1], [PresenceCheck::count(), count($this->alerts()), $this->told()]);
        $this->assertStringContainsString('لا يُجيب منذ اليوم 10:05: لم يردّ في المهلة.', $this->shown($this->site)['said']);
        // جوابٌ واحدٌ لا يُغلقه، واثنان يُغلقانه
        $this->read($this->site, '2026-07-02 18:05', true);
        $this->look('2026-07-02 18:06');
        $this->assertSame([['down', '07-02 10:05', null]], $this->spans());
        $this->read($this->site, '2026-07-02 18:10', true);
        $this->look('2026-07-02 18:11');
        $this->assertSame([[['down', '07-02 10:05', '07-02 18:11 fixed']], []], [$this->spans(), $this->alerts()]);
        $this->assertSame([1, '2026-07-02'], [$this->shown($this->site)['downs'], $this->shown($this->site)['down_last']]);
        // انقطاعٌ آخر: صفٌّ آخر وخبرٌ آخر
        $this->goes($this->site, '2026-07-03 09:00', false);
        $this->assertSame([2, 1, 2], [PresenceCheck::count(), count($this->alerts()), $this->told()]);
    }

    public function test_ما_لا_نعرفه_لا_يُقال_فيه_متوقف(): void
    {
        // يردّ ويمنع البرامج: قد يراه الزائر
        $this->goes($this->site, '2026-07-02 10:00', false, ['code' => 403]);
        $s = $this->shown($this->site);
        $this->assertSame(['shut', []], [$s['state'], $s['issues']]);
        $this->assertStringContainsString('فلا نعرف ما يراه الزائر', $s['said']);
        // ثلاثُ ضغطاتٍ متتابعةٍ على «افحص الآن» ليست عطلاً
        $b = $this->site('المدوّنة', 'https://blog.example.test/');
        foreach (['10:00:00', '10:00:20', '10:00:40'] as $at) $this->read($b, '2026-07-02 ' . $at, false);
        $this->look('2026-07-02 10:01');
        $this->assertSame([[], 'shaky'], [$this->spans(), $this->shown($b)['state']]);
        // لم يُفحص قطّ
        $c = $this->site('موقعٌ جديد', 'https://new.example.test/');
        $this->look('2026-07-02 10:02');
        $this->assertSame(['unread', 'لم يُفحص بعد، فلا نعرف إن كان يُجيب.', null], [$this->shown($c)['state'], $this->shown($c)['said'], $this->shown($c)['percent']]);
        $this->assertSame([], $this->spans());
    }

    public function test_انقطاعُ_الفحص_لا_يفتح_ولا_يُغلق(): void
    {
        $this->goes($this->site, '2026-07-02 10:00', false);
        $this->assertCount(1, $this->alerts());
        // توقّف المراقبُ يومين: ما كان مفتوحاً يبقى، والشاشةُ تقول لا نعرف
        $this->look('2026-07-04 10:00');
        $this->assertSame([[['down', '07-02 09:50', null]], 1], [$this->spans(), count($this->alerts())]);
        $s = $this->shown($this->site);
        $this->assertSame(['unread', 'لا فحصَ منذ 2026-07-02 10:00، فلا نعرف حالَه الآن.'], [$s['state'], $s['said']]);
    }

    public function test_ما_لم_يعد_يُتابَع_يُغلق_بلا_قول_إنه_عاد(): void
    {
        $sites = [];
        foreach (['off', 'work', 'gone', 'moved'] as $k) $this->goes($sites[$k] = $this->site($k, "https://{$k}.example.test/"), '2026-07-02 10:00', false);
        $this->assertCount(4, $this->alerts());
        $sites['off']->update(['monitor_on' => false]);
        $sites['work']->update(['status' => 'صيانة']);
        $sites['gone']->delete();
        $sites['moved']->update(['company_id' => $this->company('شركة باء')->id]);
        $this->look('2026-07-02 10:05');
        $this->assertSame([], $this->alerts());
        $this->assertSame(['gone' => 'off', 'moved' => 'off', 'off' => 'unwatched', 'work' => 'unwatched'], collect($sites)->map(fn ($w) => PresenceCheck::query()->where('record_id', $w->id)->sole()->ended)->sortKeys()->all());
        // وموقعٌ «متوقف» بقصدٍ لا يُنبَّه عنه
        $this->goes($this->site('أرشيف', 'https://archive.example.test/', ['status' => 'متوقف']), '2026-07-02 10:30', false);
        $this->assertSame([], $this->alerts());
    }

    public function test_القدرةُ_المطفأة_لا_تُنبّه_وتُغلق_ما_كان(): void
    {
        $this->goes($this->site, '2026-07-02 10:00', false);
        $this->feature(SectionAccess::PRESENCE, null, false);
        $this->look('2026-07-02 10:05');
        $this->assertSame([[], 'off'], [$this->alerts(), PresenceCheck::sole()->ended]);
        $this->goes($this->site, '2026-07-02 11:00', false);
        $this->assertSame([1, []], [PresenceCheck::count(), $this->alerts()]);
        // وشركةٌ أخرى لم تُفعَّل لها لا يُنظر في مواقعها
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::PRESENCE);
        $this->goes($this->site('موقعُ باء', 'https://b.example.test/', ['company_id' => $other->id]), '2026-07-02 11:30', false);
        $this->assertSame(0, PresenceCheck::where('company_id', $other->id)->count());
    }

    public function test_الشهادةُ_خبرٌ_واحدٌ_يُحدَّث_ويُغلق_بالتجديد(): void
    {
        $this->cert($this->site, '2026-07-02', '2026-07-10');
        $this->goes($this->site, '2026-07-02 10:00', true);
        $this->look('2026-07-02 10:10');
        $this->assertSame([['cert', '07-02 10:00', null]], $this->spans());
        $this->assertSame(['شهادةُ موقع «متجر الشركة» تنتهي قريباً'], $this->alerts());
        $key = PresenceWatch::key(PresenceCheck::sole());
        $this->assertSame(['نهايتُها 2026-07-10، ولم تُجدَّد بعد. قرأناها من الموقع نفسِه في 2026-07-02.', 'medium'], array_values((array) DB::table('alert_instances')->where('dedup_key', $key)->first(['body', 'severity'])));
        $this->travelTo('2026-07-10 00:10');
        $this->assertSame('تنتهي في 2026-07-10، وهو اليوم. قرأناها من الموقع في 2026-07-02.', $this->shown($this->site)['cert']['said']);
        // انتهت والموقعُ يُجيب (لا يفحصها عنوانُ http): التنبيهُ نفسُه يشتدّ
        $this->goes($this->site, '2026-07-10 13:00', true);
        $this->assertSame([['انتهت شهادةُ موقع «متجر الشركة»'], 1, 'high'], [$this->alerts(), PresenceCheck::count(), DB::table('alert_instances')->where('dedup_key', $key)->value('severity')]);
        // جُدّدت
        $this->cert($this->site, '2026-07-11', '2026-10-08', '2026-07-10');
        $this->goes($this->site, '2026-07-11 10:00', true);
        $this->assertSame([[], 'fixed'], [$this->alerts(), PresenceCheck::sole()->ended]);
    }

    public function test_موقعٌ_توقّف_لشهادته_خبرٌ_واحد(): void
    {
        $this->cert($this->site, '2026-07-02', '2026-08-30');
        $this->goes($this->site, '2026-08-30 13:00', false, ['error' => 'cURL error 60: SSL certificate has expired']);
        $this->assertSame([[['down', '08-30 12:50', null]], ['موقعُ «متجر الشركة» لا يُجيب']], [$this->spans(), $this->alerts()]);
        $this->assertStringContainsString('شهادتُه لا تُقبل', (string) DB::table('alert_instances')->where('dedup_key', 'like', 'presence:%')->value('body'));
    }

    public function test_شهادةٌ_قصيرةُ_العمر_لا_تُقلق_كلَّ_يوم(): void
    {
        // عمرُها ستةُ أيام: تُجدَّد كلَّ بضعة أيام، وأسبوعان قبل نهايتها كلُّ عمرها
        $this->cert($this->site, '2026-07-02', '2026-07-07', '2026-07-01');
        $this->goes($this->site, '2026-07-02 10:00', true);
        $this->assertSame([], $this->spans());
        $this->look('2026-07-05 13:00');
        $this->assertSame(['cert'], array_column($this->spans(), 0));
    }

    public function test_تاريخٌ_مكتوبٌ_وله_قاعدة_لا_يصل_عنه_خبران(): void
    {
        $this->site->update(['ssl_expiry' => '2026-07-10']);
        AlertRule::create(['name' => 'شهادات', 'mod' => 'websites', 'field' => 'sslExpiry', 'op' => 'قبل انتهائه بأيام', 'value' => '21', 'status' => 'مفعّلة']);
        $this->cert($this->site, '2026-07-02', '2026-07-10');
        $this->goes($this->site, '2026-07-02 10:00', true);
        $this->assertSame([[], ['cert']], [$this->alerts(), array_column($this->spans(), 0)]);
        // وانتهاؤها يُقال: قاعدةُ الاقتراب لا تقوله
        $this->goes($this->site, '2026-07-10 13:00', true);
        $this->assertSame(['انتهت شهادةُ موقع «متجر الشركة»'], $this->alerts());
    }

    public function test_إن_أخفقت_كلُّها_معاً_قيل_قد_يكون_من_عندنا(): void
    {
        $b = $this->site('المدوّنة', 'https://blog.example.test/');
        foreach ([10, 5, 0] as $ago) foreach ([$this->site, $b] as $w) $this->read($w, "2026-07-02 10:" . sprintf('%02d', 30 - $ago), false);
        $this->look('2026-07-02 10:31');
        $this->assertSame([2, 2], [count($this->alerts()), DB::table('alert_instances')->where('body', 'like', '%قد يكون الانقطاعُ من عندنا%')->count()]);
    }

    public function test_من_يُخبَر(): void
    {
        $manager = $this->reader([$this->co->id], self::presenceMatrix());
        $far = $this->reader([$this->company('شركة باء')->id], self::presenceMatrix());
        $blind = $this->reader([$this->co->id], ['tasks' => ['v' => 1]]);
        $masked = $this->reader([$this->co->id], self::presenceMatrix(), ['field_rules' => ['websites' => ['name' => 'hide']]]);
        $told = [];
        foreach (['m' => $manager, 'far' => $far, 'blind' => $blind, 'masked' => $masked] as $k => $u) {
            $w = $this->site('موقع ' . $k, "https://{$k}.example.test/", ['dev_id' => $u->id]);
            $this->goes($w, '2026-07-02 10:00', false);
            $told[$k] = DB::table('notifications_hub')->where('user_id', $u->id)->count();
        }
        $this->assertSame(['m' => 1, 'far' => 0, 'blind' => 0, 'masked' => 0], $told);
        // ومديرُ مشروع الموقع
        $p = $this->project('إطلاق المتجر', ['manager_id' => $manager->id]);
        $this->goes($this->site('موقعُ المشروع', 'https://p.example.test/', ['project_id' => $p->id, 'dev_id' => null]), '2026-07-02 11:00', false);
        $this->assertSame(2, DB::table('notifications_hub')->where('user_id', $manager->id)->count());
    }

    public function test_المراقبُ_القائمُ_نفسُه_من_أوله_إلى_آخره(): void
    {
        $asked = [];
        Http::fake(function (Request $r) use (&$asked) {
            $asked[] = $r->url();
            if (str_contains($r->url(), 'slow')) throw new ConnectionException('cURL error 28: Operation timed out');

            return Http::response('', 200);
        });
        $this->app->instance('hub.dns', fn (string $h) => str_contains($h, 'gone') ? [] : ['93.184.216.34']);
        $gone = $this->site('نطاقٌ انتهى', 'https://gone.example.test/');
        $slow = $this->site('بطيء', 'https://slow.example.test/');
        $arabic = $this->site('عربي', 'https://متجر.example.test/');
        foreach (['10:00', '10:05', '10:10', '10:15'] as $at) {
            $this->travelTo('2026-07-02 ' . $at);
            $this->artisan('hub:uptime-check')->assertExitCode(0);
        }
        $this->look('2026-07-02 10:16');
        $this->assertSame(['up', 'down', 'down', 'up'], array_map(fn ($w) => $this->shown($w)['state'], [$this->site, $gone, $slow, $arabic]));
        $this->assertStringContainsString('لا عنوانَ لنطاقه', $this->shown($gone)['said']);
        $this->assertSame([false, true], [str_contains(implode(' ', $asked), 'gone'), str_contains(implode(' ', $asked), 'https://xn--')]);
        $this->assertSame(2, count($this->alerts()));
        $this->assertSame('100', $this->shown($this->site)['percent']);
        $this->read($slow, '2026-07-02 10:20', true);
        $this->travelTo('2026-07-02 10:21');
        foreach ([$this->site, $gone, $slow] as $w) $this->assertSame((string) hub_uptime('websites', $w->id)['pct'], $this->shown($w)['percent'], 'اللوحةُ القائمة تقول ما تقوله هذه');
    }

    public function test_قراءةُ_الشهادة_من_الاتصال(): void
    {
        $this->assertSame(['from' => gmmktime(0, 0, 0, 5, 1, 2026), 'to' => gmmktime(23, 59, 59, 7, 30, 2026)], Uptime::certificate(['certinfo' => [['Subject' => 'CN = shop', 'Start date' => 'May  1 00:00:00 2026 GMT', 'Expire date' => 'Jul 30 23:59:59 2026 GMT'], ['Expire date' => 'Jan  1 00:00:00 2040 GMT']]]));
        foreach ([[], ['certinfo' => []], ['certinfo' => [[]]], ['certinfo' => [['Expire date' => 'غيرُ تاريخ']]], ['certinfo' => 'x'], ['certinfo' => [['Expire date' => ['x']]]]] as $none) $this->assertNull(Uptime::certificate($none));
    }

    public function test_قراءاتٌ_كثيرةٌ_بعددٍ_ثابتٍ_من_الاستعلامات(): void
    {
        $ids = [$this->site->id];
        for ($i = 0; $i < 12; $i++) $ids[] = $this->site("م{$i}", "https://m{$i}.example.test/")->id;
        foreach ($ids as $id) for ($i = 0; $i < 4; $i++) hub_metric_put('websites', $id, 'up', 1, now()->subMinutes($i * 5), 'sync');
        DB::enableQueryLog();
        $r = SiteReading::many($ids);
        $this->assertSame([3, 13, 4], [count(DB::getQueryLog()), count($r), $r[$this->site->id]->checks]);
        $this->assertSame([], SiteReading::many([]));
    }

    public function test_ما_انتهى_لا_يُعدَّل_ولا_يُحذف(): void
    {
        $this->goes($this->site, '2026-07-02 10:00', false);
        $this->goes($this->site, '2026-07-02 11:00', true);
        $c = PresenceCheck::sole();
        foreach ([fn () => $c->update(['ended' => 'off']), fn () => $c->delete()] as $try) {
            try {
                $try();
                $this->fail('كُتب على ما انتهى');
            } catch (\LogicException) {
            }
        }
        $this->assertSame('fixed', $c->refresh()->ended);
    }
}
