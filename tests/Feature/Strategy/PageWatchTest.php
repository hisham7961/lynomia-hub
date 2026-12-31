<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\WatchedPage;
use App\Models\Strategy\WatchedPageChange;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Strategy\Market\MarketWatch;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PageWatch;
use App\Support\Insights\Strategy\SectionAccess;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** تغيُّرٌ واحدٌ خبرٌ واحد. وما تعذّر ليس تغيُّراً ولا ثباتاً */
class PageWatchTest extends TestCase
{
    use PageFixture;

    private const SAME = ['باقة البداية 20 د.ك شهرياً', 'باقة النمو 45 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
    }

    public function test_أوّلُ_نظرةٍ_تتعلّم_ثم_كلُّ_تغيُّرٍ_خبرٌ_واحد(): void
    {
        $p = $this->watch();
        $this->assertSame(['read', 'باقات متاجر الخليج', 0, []], [$p->last, $p->title, WatchedPageChange::count(), $this->alerts()]);
        $this->assertSame('كما هي منذ 2026-07-02. قُرئت في 2026-07-02', $this->shown($p)['said']);

        // الكتابةُ الأخرى للسطر نفسِه، وترتيبُه، ووقتٌ في الصفحة: ليست تغيُّراً
        $this->next('2026-07-03', ['آخر تحديث: 10:32', 'دعمٌ على مدار الساعة لكل الباقات', 'باقة النمو ٤٥ د.ك  شهرياً', 'باقة البدايه 20 د.ك شهريا']);
        $this->assertSame([0, 'read', '2026-07-03'], [WatchedPageChange::count(), $p->refresh()->last, $p->read_at->toDateString()]);

        $this->next('2026-07-04', ['باقة البداية 20 د.ك شهرياً', 'باقة النمو 39 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
        $c = WatchedPageChange::sole();
        $this->assertSame(['text', ['باقة النمو 39 د.ك شهرياً'], 1, 1, '2026-07-04', '2026-07-03'], [$c->kind, $c->added, $c->added_count, $c->gone_count, $c->seen_at->toDateString(), $c->since->toDateString()]);
        $this->assertSame(['تغيّرت صفحة «أسعار باقاتهم»'], $this->alerts());
        $a = DB::table('alert_instances')->where('dedup_key', 'market:page:' . $c->id)->sole();
        $this->assertSame(['جدّ فيها سطر واحد، وذهب منها سطر واحد. آخرُ قراءةٍ قبلها في 2026-07-03.', 1, $this->rival->id], [$a->body, (int) $a->count, $a->record_id]);
        $this->assertStringNotContainsString('39', $a->title . $a->body . DB::table('notifications_hub')->pluck('text')->implode(' '), 'ما كتبه غريبٌ لا يدخل إشعاراً');

        // قراءةٌ ثانيةٌ في اليوم نفسه وفي غده: الخبرُ لا يُعاد
        $this->artisan('hub:page-watch');
        $this->next('2026-07-05', ['باقة البداية 20 د.ك شهرياً', 'باقة النمو 39 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات']);
        $this->assertSame([1, 1, 1], [WatchedPageChange::count(), count($this->alerts()), DB::table('notifications_hub')->where('user_id', $this->rep->id)->count()]);

        // تغيُّرٌ ثانٍ قبل أن يُقرأ الأول: تنبيهٌ واحدٌ مفتوح يقول إن خبرين ينتظران
        $this->next('2026-07-06', ['باقة البداية 20 د.ك شهرياً', 'دعمٌ على مدار الساعة لكل الباقات', 'باقة المؤسسات', 'اتصل بنا']);
        $this->assertCount(1, $this->alerts());
        $last = WatchedPageChange::query()->orderByDesc('id')->firstOrFail();
        $this->assertStringContainsString('تغيُّران لم يُقرأ بعد', DB::table('alert_instances')->where('dedup_key', 'market:page:' . $last->id)->value('body'));
        $this->assertSame(2, $this->shown($p)['waiting']);
        PageDesk::done($this->rep, $p, $last->id);
        $this->assertSame([[], 0, $this->rep->id], [$this->alerts(), $this->shown($p)['waiting'], $last->refresh()->done_by]);
    }

    public function test_ما_تعذّر_ليس_تغيُّراً_ولا_ثباتاً(): void
    {
        $p = $this->watch();
        $prints = $p->prints;
        foreach ([[500, 'عطل', []], [403, 'ممنوع', []], false, [200, '{}', ['Content-Type' => 'application/json']], [200, '<html><body><div id=app></div></body></html>', []], [200, self::html(['خطوةٌ واحدة'], 'Just a moment...'), []], [302, '', ['Location' => 'https://other.example.test/plans']]] as $k => $bad) {
            $this->web[self::PAGE] = $bad;
            WatchedPage::query()->whereKey($p->id)->update(['tried_at' => null]);
            $said = PageDesk::look($this->rep, $p);
            $this->assertStringStartsWith('لم تُقرأ الصفحة: ', $said);
            $this->assertStringNotContainsString('كما هي', $this->shown($p)['said']);
            $this->assertSame([['failed', 'closed', 'failed', 'not_page', 'empty', 'closed', 'elsewhere'][$k], $prints, 0, $k + 1], [$p->refresh()->last, $p->prints, WatchedPageChange::count(), $p->misses]);
        }
        $this->assertSame(['تعذّرت قراءةُ صفحة «أسعار باقاتهم»'], $this->alerts('market:%'));
        $this->assertStringContainsString('آخرُ ما قرأناه منها في 2026-07-02', $this->shown($p)['said']);
        // عادت كما كانت: لا خبرَ عن الصفحة، ويُغلق تنبيهُ التعذّر
        $this->next('2026-07-20', self::SAME);
        $this->assertSame([[], 0, 0], [$this->alerts('market:%'), WatchedPageChange::count(), $p->refresh()->misses]);
    }

    public function test_اختفاءُ_الصفحة_يُقال_مرةً_بعد_مرتين(): void
    {
        $p = $this->watch();
        $this->web[self::PAGE] = [404, '', []];
        $this->travelTo('2026-07-03 10:00');
        $this->artisan('hub:page-watch');
        $this->assertSame([[], 'gone'], [$this->alerts(), $p->refresh()->last]);
        foreach (['2026-07-04', '2026-07-11', '2026-07-18'] as $day) {
            $this->travelTo($day . ' 10:00');
            $this->artisan('hub:page-watch');
        }
        $this->assertSame([['اختفت صفحة «أسعار باقاتهم»'], 1], [$this->alerts('market:%'), WatchedPageChange::count()]);
        $this->next('2026-07-25', self::SAME);
        $this->assertSame([['عادت صفحة «أسعار باقاتهم»'], ['back', 'gone']], [$this->alerts('market:%'), WatchedPageChange::query()->orderByDesc('id')->pluck('kind')->all()]);
        $this->next('2026-07-26', self::SAME);
        $this->assertSame(2, WatchedPageChange::count());
    }

    public function test_كلماتٌ_تهمّ_وحدَها(): void
    {
        $p = $this->watch(['words' => 'باقة النمو، تخفيض']);
        $this->next('2026-07-03', ['باقة البداية 25 د.ك شهرياً', 'باقة النمو 45 د.ك شهرياً', 'خبرٌ جديد لا يهمّ']);
        $this->assertSame(0, WatchedPageChange::count());
        $this->next('2026-07-04', ['باقة البداية 25 د.ك شهرياً', 'باقة النُّمو ٣٩ د.ك شهرياً', 'خبرٌ جديد لا يهمّ']);
        $c = WatchedPageChange::sole();
        $this->assertSame([['باقة النُّمو ٣٩ د.ك شهرياً'], ['باقة النمو 45 د.ك شهرياً'], 'medium'], [$c->added, $c->was, DB::table('alert_instances')->where('dedup_key', 'market:page:' . $c->id)->value('severity')]);
        // ما يهمّ تبدّل: ما حُفظ كان عن كلامٍ آخر، فتبدأ من جديد بلا خبر
        PageDesk::edit($this->rep, $p, ['name' => $p->name, 'words' => 'باقة المؤسسات', 'every' => 'day', 'rival' => $this->rival->id]);
        $this->next('2026-07-05', ['باقة البداية 25 د.ك شهرياً']);
        $this->assertSame([1, 'لا نجد فيها ما يهمّك. قُرئت في 2026-07-05'], [WatchedPageChange::count(), str_replace('تغيّرت في 2026-07-04. ', 'لا نجد فيها ما يهمّك. ', $this->shown($p)['said'])]);
        $this->next('2026-07-06', ['باقة البداية 25 د.ك شهرياً', 'باقة المؤسسات تبدأ من 90']);
        $this->assertSame(['باقة المؤسسات تبدأ من 90'], WatchedPageChange::query()->orderByDesc('id')->firstOrFail()->added);
    }

    public function test_صفحةٌ_تتغيّر_كلَّ_مرةٍ_تُنصح_بالتحديد(): void
    {
        $p = $this->watch();
        foreach ([3, 4, 5] as $d) $this->next("2026-07-0{$d}", ['باقة البداية 20 د.ك شهرياً', "زارنا اليوم {$d}00 زائر من كل مكان"]);
        $this->assertStringContainsString('اكتب ما يهمّك فيها', DB::table('alert_instances')->where('dedup_key', 'market:page:' . WatchedPageChange::query()->max('id'))->value('body'));
        $this->assertCount(1, $this->alerts());
        // وأثرُ التغيُّر الطويل قصير: ثمانيةُ أسطرٍ على الأكثر، وكلٌّ بمئةٍ وستين حرفاً
        $this->next('2026-07-06', array_map(fn ($n) => "سطر {$n} " . str_repeat('كلامٌ طويل ', 60), range(1, 30)));
        $c = WatchedPageChange::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([8, 30], [count($c->added), $c->added_count]);
        $this->assertLessThanOrEqual(160, max(array_map('mb_strlen', $c->added)));
        $this->assertStringNotContainsString('كلامٌ طويل', (string) json_encode($p->refresh()->getAttributes(), JSON_UNESCAPED_UNICODE), 'لا يُحفظ نصُّ الصفحة');
    }

    public function test_موعدُها_وحدُّ_اليوم(): void
    {
        $this->policy('strategy.watch_daily', '2');
        $a = $this->watch();
        $this->web['https://gov.example.test/robots.txt'] = [404, '', []];
        foreach (['a', 'b'] as $x) $this->web["https://gov.example.test/{$x}"] = self::html(['إعلانٌ عن رسومٍ جديدة للمتاجر ' . $x]);
        $b = $this->watch(['url' => 'https://gov.example.test/a', 'name' => 'إعلانات الهيئة', 'every' => 'week', 'rival' => null]);
        $c = PageDesk::add($this->rep, (string) $this->co->id, ['url' => 'https://gov.example.test/b', 'name' => 'رسومها', 'rival' => null]);
        $this->assertSame('held', PageWatch::look($c->id));
        $this->assertSame([2, '2026-07-03 00:05', null], [PageWatch::used((string) $this->co->id), $c->refresh()->next_at->format('Y-m-d H:i'), $c->last]);
        $this->assertStringContainsString('بلغت الشركةُ حدَّها اليوم', PageDesk::look($this->rep, $c));
        $this->travelTo('2026-07-03 08:00');
        $this->artisan('hub:page-watch');
        $this->assertSame(['read', '2026-07-02'], [$c->refresh()->last, $b->refresh()->read_at->toDateString()], 'الأسبوعيةُ لا تُقرأ في غدها');
        $this->assertSame('early', PageWatch::look($a->refresh()->id));
        $this->travelTo('2026-07-03 11:00');
        $this->artisan('hub:page-watch');
        $this->assertSame([2, '2026-07-04 11:00'], [PageWatch::used((string) $this->co->id), $a->refresh()->next_at->format('Y-m-d H:i')]);
        // ولا يُعاد طلبُها بيد إنسانٍ قبل دقائق
        $this->policy('strategy.watch_daily', '60');
        $this->assertStringContainsString('قبل قليل', PageDesk::look($this->rep, $a));
        $this->travelTo('2026-07-03 11:06');
        $this->assertSame('لا جديد في الصفحة منذ آخر قراءة.', PageDesk::look($this->rep, $a));
        // ولا ينظر إليها اثنان معاً
        WatchedPage::query()->whereKey($a->id)->update(['busy_until' => now()->addMinute(), 'tried_at' => null]);
        $this->assertSame('busy', PageWatch::look($a->id, true));
    }

    public function test_متوقفةٌ_أو_مطفأةٌ_لا_تُقرأ(): void
    {
        $p = $this->watch();
        PageDesk::turn($this->rep, $p, 'off');
        $this->asked = [];
        $this->next('2026-07-10', ['غيرُ ذلك كلِّه في هذا اليوم']);
        $this->assertSame([[], 'off'], [$this->asked, PageWatch::look($p->id, true)]);
        PageDesk::turn($this->rep, $p, 'on');
        $this->feature(SectionAccess::MARKET, null, false);
        $this->artisan('hub:page-watch');
        $this->assertSame([[], 'off'], [$this->asked, PageWatch::look($p->id, true)]);
        $this->feature(SectionAccess::MARKET);
        config(['hub.outbound' => 'off']);
        $this->artisan('hub:page-watch')->assertExitCode(0);
        $this->assertSame([[], 0], [$this->asked, $p->refresh()->misses], 'اتصالٌ مطفأٌ في البيئة لا يُحسب على الصفحة');
        config(['hub.outbound' => 'on']);
        $this->artisan('hub:page-watch');
        $this->assertCount(1, $this->alerts());
        PageDesk::turn($this->rep, $p, 'off');
        $this->assertSame([], $this->alerts(), 'ما أُوقف لا يبقى تنبيهُه مفتوحاً');
    }

    public function test_ما_غُيّر_والصفحةُ_تُقرأ_لا_يُكتب_جوابُ_ما_قبله(): void
    {
        $p = $this->watch(['words' => 'النمو']);
        $was = $p->only(['prints', 'last', 'read_at']);
        // أثناءَ نزولها أوقفها إنسان، ثم غيّر ما يهمّه
        foreach ([['state' => 'off'], ['state' => 'on', 'words' => 'البداية']] as $i => $meanwhile) {
            $this->travelTo('2026-07-' . (15 + $i) . ' 10:00');
            $p->refresh()->update(['state' => 'on', 'next_at' => now()]);
            $this->web[self::PAGE] = function () use ($p, $meanwhile) {
                DB::table('watched_pages')->where('id', $p->id)->update($meanwhile);

                return self::html(['باقة النمو 99 د.ك شهرياً']);
            };
            $this->assertSame('off', PageWatch::look($p->id));
            $this->assertEquals($was, $p->refresh()->only(['prints', 'last', 'read_at']));
            $this->assertNull($p->busy_until);
        }
        $this->assertSame([0, []], [WatchedPageChange::count(), $this->alerts()]);
    }

    public function test_عطلُ_صفحةٍ_لا_يوقف_غيرَها(): void
    {
        $a = $this->watch();
        $this->web['https://gov.example.test/robots.txt'] = [404, '', []];
        $this->web['https://gov.example.test/a'] = self::html(['إعلانٌ عن رسومٍ جديدة للمتاجر']);
        $b = $this->watch(['url' => 'https://gov.example.test/a', 'name' => 'إعلانات الهيئة', 'rival' => null]);
        WatchedPageChange::creating(fn () => throw new \RuntimeException('عطل'));
        $this->travelTo('2026-07-03 10:00');
        $this->web[self::PAGE] = self::html(['كلُّ شيءٍ تغيّر في هذه الصفحة اليوم']);
        $this->artisan('hub:page-watch')->assertExitCode(1);
        $this->assertSame(['2026-07-02', '2026-07-03'], [$a->refresh()->read_at->toDateString(), $b->refresh()->read_at->toDateString()]);
    }

    public function test_الخبرُ_يصير_تاريخاً_ومن_يقرؤه(): void
    {
        $p = $this->watch();
        $this->next('2026-07-03', ['باقة النمو 39 د.ك شهرياً مع دعمٍ كامل']);
        $n = \App\Models\HubNotification::query()->where('user_id', $this->rep->id)->sole();
        $this->assertSame(['market_pages', (string) $this->co->id], [NotificationLink::screen($n)['name'], NotificationLink::screen($n)['params']['company']]);
        $this->assertFalse(NotificationLink::withheld($this->rep, $n));
        $this->actingAs($this->rep)->get($n->link)->assertOk()->assertSee('باقة النمو 39');
        $this->feature(SectionAccess::MARKET, null, false);
        $this->assertTrue(NotificationLink::withheld($this->rep, $n));
        $this->feature(SectionAccess::MARKET);
        $this->travelTo('2026-07-18 11:00');
        MarketWatch::sweep();
        $this->assertSame([[], 1], [$this->alerts(), $this->shown($p)['waiting']], 'يُغلق التنبيهُ ويبقى الخبرُ في الصفحة');
    }

    public function test_ما_رُئي_لا_يُعدَّل_ولا_يُحذف(): void
    {
        $this->watch();
        $this->next('2026-07-03', ['باقة النمو 39 د.ك شهرياً مع دعمٍ كامل']);
        $c = WatchedPageChange::sole();
        foreach ([fn () => $c->update(['added' => ['غيرُه']]), fn () => $c->delete()] as $bad) {
            try {
                $bad();
                $this->fail('قُبل');
            } catch (\LogicException) {
                $c->refresh();
            }
        }
        $this->assertSame(['باقة النمو 39 د.ك شهرياً مع دعمٍ كامل'], $c->added);
    }
}
