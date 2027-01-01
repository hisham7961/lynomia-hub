<?php

namespace Tests\Feature\Research;

use App\Models\Company;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Models\Strategy\WatchedPage;
use App\Models\User;
use App\Support\Ai\Sources\RobotsRules;
use App\Support\Ai\Sources\SiteReader;
use App\Support\Insights\Strategy\Market\PageWatch;
use App\Support\Research\Limits\DayLimits;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Rules\ReadingStop;
use App\Support\Research\Rules\Sites;
use App\Support\Research\Way\Door;
use App\Support\Research\Way\Errand;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** (C-050) مفتاحُ الإيقاف والمواقعُ والدورُ والحدود: تُسأل قبل كلِّ طلب، وما مُنع لسببٍ من عندنا ليس قولاً عن الصفحة */
class OutsideRulesTest extends TestCase
{
    use PageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-03-01 10:00:00');
        Sleep::fake();
        if (! in_array($this->name(), ['test_a_watched_page_we_did_not_ask_for_is_not_a_page_that_failed', 'test_a_site_that_asks_us_away_is_left_and_still_told', 'test_a_broken_page_does_not_hold_the_others_of_its_site', 'test_a_day_between_requests_does_not_starve_the_pages_of_a_site', 'test_a_page_that_is_late_says_since_when_and_why'], true)) $this->seedCore();
    }

    /** @return array<string, mixed> */
    private function visit(string $url, bool $strange = true, ?Errand $e = null): array
    {
        return Door::get($url, 'test', 'Test/1.0', 5000, 5, 3, strange: $strange, errand: $e);
    }

    private function ok(): void
    {
        Http::fake(['*' => Http::response('نص', 200, ['Content-Type' => 'text/html'])]);
    }

    public function test_the_switch_stops_the_next_hop_of_a_page_already_being_read(): void
    {
        Http::fake(function ($r) {
            if (str_ends_with($r->url(), '/1')) {
                ReadingStop::stop($this->owner, 'شكوى من موقع');

                return Http::response('', 302, ['Location' => 'https://out.example.com/2']);
            }

            return Http::response('وصل');
        });
        foreach ([true, false] as $strange) {
            DB::table(ReadingStop::TABLE)->delete();
            $r = $this->visit('https://out.example.com/1', $strange);
            $this->assertSame([false, Manners::STOPPED, ''], [$r['ok'], $r['error'], $r['body']]);
        }
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/2'));
        $this->assertSame(Manners::STOPPED, $this->visit('https://else.example.com/')['error']);
        ReadingStop::go($this->owner);
        $this->assertTrue($this->visit('https://else.example.com/')['ok']);
        $this->assertSame(1, DB::table(ReadingStop::TABLE)->count(), 'يبقى صفُّ الإيقاف بعد رفعه');
    }

    /** `robots.txt` طلبٌ إلى الخارج كغيره */
    public function test_the_switch_stops_robots_too_and_is_seen_after_the_wait(): void
    {
        $this->ok();
        ReadingStop::stop($this->owner, 'توقف');
        SiteReader::robots('https://out.example.com/', true);
        Http::assertNothingSent();
        ReadingStop::go($this->owner);

        $this->visit('https://out.example.com/a');
        Sleep::whenFakingSleep(fn () => ReadingStop::stop($this->owner, 'ضُغط ونحن ننتظر الدور'));
        $this->assertSame(Manners::STOPPED, $this->visit('https://out.example.com/b')['error']);
        Http::assertSentCount(1);
    }

    public function test_a_closed_site_closes_what_is_under_it_and_nothing_beside_it(): void
    {
        $this->ok();
        DB::table(Sites::TABLE)->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'host' => 'example.com', 'standing' => 'closed']);
        foreach (['https://example.com/', 'https://www.example.com/', 'https://a.b.example.com/'] as $u) $this->assertSame(Manners::CLOSED, $this->visit($u, false)['error'], $u);
        foreach (['https://notexample.com/', 'https://example.org/'] as $u) $this->assertTrue($this->visit($u, false)['ok'], $u);
        DB::table(Sites::TABLE)->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'host' => 'api.example.com', 'standing' => 'allowed']);
        $this->assertFalse(Sites::allowed('api.example.com'), 'مُنع ما فوقه');
    }

    public function test_a_strange_site_is_asked_at_its_pace_and_ours_is_not(): void
    {
        $this->ok();
        $this->visit('https://out.example.com/a');
        Sleep::assertNeverSlept();
        $this->visit('https://out.example.com/b');
        Sleep::assertSlept(fn ($d) => (int) $d->totalSeconds === 3, 1);
        // طلب الموقعُ دقيقة: لا ننتظرها في الطلب، ونعود بعدها
        $this->travel(1)->hours();
        Sites::robotsSaid('out.example.com', 60);
        $this->assertTrue($this->visit('https://out.example.com/c')['ok']);
        $this->travel(5)->seconds();
        $before = DayLimits::used(['all'])['all'];
        $this->assertSame(Manners::WAITS, $this->visit('https://out.example.com/d')['error']);
        $this->assertSame($before, DayLimits::used(['all'])['all'], 'ما لم يُطلب لا يُحسب');
        $this->travel(56)->seconds();
        $this->assertTrue($this->visit('https://out.example.com/e')['ok']);
        foreach (range(1, 5) as $i) $this->assertTrue($this->visit('https://ours.example.com/' . $i, false)['ok']);
        Sleep::assertSleptTimes(1);
    }

    public function test_each_limit_holds_and_what_is_refused_costs_nothing(): void
    {
        $this->ok();
        $a = (string) Company::create(['name_ar' => 'أ'])->id;
        $b = (string) Company::create(['name_ar' => 'ب'])->id;
        DB::table(DayLimits::OF_COMPANIES)->insert(['company_id' => $a, 'a_day' => 2]);
        foreach ([true, true, false] as $i => $goes) $this->assertSame($goes, $this->visit("https://s{$i}.example.com/", false, new Errand($a))['ok'], (string) $i);
        $this->assertSame([2, 2], [DayLimits::used(["c:{$a}"])["c:{$a}"], DayLimits::used(['all'])['all']]);
        $this->assertTrue($this->visit('https://s9.example.com/', false, new Errand($b))['ok'], 'وغيرُها يقرأ');
        $this->hubSetting('research.site_daily', '1');
        $this->assertSame(Manners::FULL, $this->visit('https://s9.example.com/2', false, new Errand($b))['error']);
        $this->assertSame(1, DayLimits::used(["c:{$b}"])["c:{$b}"], 'امتلأ الموقعُ فلم يُحسب على الشركة');
        $this->travel(1)->days();
        $this->assertTrue($this->visit('https://s9.example.com/3', false, new Errand($b))['ok']);
        $this->hubSetting('research.all_daily', '1');
        $this->assertSame(Manners::FULL, $this->visit('https://s8.example.com/', false)['error']);
    }

    public function test_a_failing_site_rests_and_one_that_asks_for_time_gets_it(): void
    {
        Http::fake(['down.example.com/*' => fn () => throw new ConnectionException('x'), 'busy.example.com/*' => Http::response('', 429, ['Retry-After' => '7200']), '*' => Http::response('لا', 404)]);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame('CONNECT', $this->visit('https://down.example.com/')['error']);
            $this->travel(1)->minutes();
        }
        $this->assertSame(Manners::RESTS, $this->visit('https://down.example.com/')['error']);
        $this->travel(30)->minutes();
        $this->assertSame('CONNECT', $this->visit('https://down.example.com/')['error']);
        $this->visit('https://busy.example.com/');
        $this->travel(119)->minutes();
        $this->assertSame(Manners::RESTS, $this->visit('https://busy.example.com/')['error']);
        for ($i = 0; $i < 7; $i++) { $this->visit('https://fine.example.com/' . $i); $this->travel(1)->minutes(); }
        $this->assertFalse(Sites::rests('fine.example.com'), '«غير موجودة» جوابٌ لا تعثّر');
    }

    public function test_robots_may_ask_for_time_between_two_requests(): void
    {
        $txt = "User-agent: *\nCrawl-delay: 2.5\nDisallow: /x\n\nUser-agent: LynomiaHub-SiteReader\nCrawl-delay: 20\nDisallow: /y";
        $r = RobotsRules::of($txt, 'LynomiaHub-SiteReader');
        $this->assertSame(20, $r->delay);
        $this->assertSame(20, RobotsRules::from($r->kept())->delay);
        $this->assertSame(3, RobotsRules::of("User-agent: *\nCrawl-delay: 2.5", 'LynomiaHub-SiteReader')->delay);
        $this->assertNull(RobotsRules::from(['rules' => [], 'unread' => null])->delay, 'ما حُفظ قبل هذا');
    }

    /** صفحةٌ لم نطلبها لم تتعطّل: لا إخفاقَ عليها ولا تنبيهَ ولا نظرةَ محسوبة، وتعود */
    public function test_a_watched_page_we_did_not_ask_for_is_not_a_page_that_failed(): void
    {
        $this->bootPages();
        $p = $this->watch();
        $this->travel(2)->days();
        DB::table(DayLimits::OF_COMPANIES)->insert(['company_id' => $this->co->id, 'a_day' => 0]);
        $n = count($this->asked);
        $before = $p->refresh()->only(['state', 'last', 'misses', 'prints']);
        $this->assertSame(Manners::FULL, PageWatch::look($p->id));
        $this->assertSame($before, $p->refresh()->only(['state', 'last', 'misses', 'prints']));
        $this->assertSame(0, $p->looks);
        $this->assertNotContains(self::PAGE, array_slice($this->asked, $n));
        $this->assertTrue($p->next_at->isTomorrow());
        $this->assertStringContainsString('حدَّ اليوم', PageWatch::answer(Manners::FULL, $p));
        $this->assertSame([], $this->alerts('market:unread:%'));

        DB::table(DayLimits::OF_COMPANIES)->delete();
        ReadingStop::stop($this->owner, 'صيانة');
        $this->travel(1)->days();
        $this->assertSame(0, PageWatch::run()['looked']);
        $this->assertSame(Manners::STOPPED, PageWatch::look($p->id));
        ReadingStop::go($this->owner);
        $this->travel(2)->hours();
        $this->assertSame('same', PageWatch::look($p->id), 'ويُقرأ حين يعود');
    }

    public function test_only_the_owner_governs_it_and_each_decision_stays(): void
    {
        $this->actingAs($this->owner)->get(route('outside.index'))->assertOk()->assertSee('القراءة تعمل');
        $this->post(route('outside.stop'), ['why' => ''])->assertSessionHasErrors('why');
        $this->post(route('outside.stop'), ['why' => 'شكوى'])->assertRedirect();
        $this->post(route('outside.stop'), ['why' => 'ثانية'])->assertRedirect();
        $this->assertSame(1, DB::table(ReadingStop::TABLE)->count());
        $this->get(route('outside.index'))->assertSee('القراءة متوقفة')->assertSee('شكوى');
        $this->post(route('outside.go'))->assertRedirect();
        $this->assertFalse(ReadingStop::on());
        $this->post(route('outside.site'), ['host' => 'https://WWW.Example.com/x', 'standing' => 'closed', 'why' => 'طلبوا ذلك'])->assertSessionHasNoErrors();
        $this->assertTrue(Sites::closed('shop.example.com'));
        $this->post(route('outside.site'), ['host' => 'ليس موقعاً', 'standing' => 'closed', 'why' => 'x'])->assertSessionHasErrors('host');
        $c = Company::create(['name_ar' => 'ج']);
        $this->post(route('outside.limit'), ['company' => $c->id, 'a_day' => '0'])->assertSessionHasNoErrors();
        $this->assertSame(0, DayLimits::company($c->id));
        $this->post(route('outside.limit'), ['company' => $c->id, 'a_day' => ''])->assertSessionHasNoErrors();
        $this->assertSame(1000, DayLimits::company($c->id));
        $this->get(route('outside.index'))->assertOk()->assertSee('example.com');
        foreach ([ReadingStop::AUDIT_STOP, ReadingStop::AUDIT_GO, \App\Http\Controllers\Web\OutsideReadingController::AUDIT_SITE] as $a) $this->assertDatabaseHas('audits', ['action' => $a]);

        foreach ([$this->employee, $this->viewer] as $u) {
            $this->actingAs($u)->get(route('outside.index'))->assertForbidden();
            foreach (['stop' => ['why' => 'x'], 'go' => [], 'site' => ['host' => 'a.com', 'standing' => 'open', 'why' => 'x'], 'limit' => ['company' => $c->id, 'a_day' => 5]] as $to => $d) $this->post(route("outside.{$to}"), $d)->assertForbidden();
        }
    }

    /** إيقافٌ وُضع بعد النسخة لا ترفعه استعادتُها، وموقعٌ مُنع بعدها لا يعود، وحدٌّ خُفض لا يرتفع */
    public function test_restoring_an_older_backup_does_not_lift_the_stop(): void
    {
        $c = Company::create(['name_ar' => 'د']);
        DB::table(DayLimits::OF_COMPANIES)->insert(['company_id' => $c->id, 'a_day' => 900]);
        DB::table(Sites::TABLE)->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'host' => 'example.com', 'standing' => 'allowed']);
        ReadingStop::stop($this->owner, 'قديم');
        ReadingStop::go($this->owner);
        $this->artisan('hub:backup')->assertExitCode(0);
        $files = glob(storage_path('app/backups/hub-*.json')) ?: [];
        usort($files, fn ($a, $b) => filemtime($b) <=> filemtime($a));
        rename($files[0], $file = storage_path('app/backups/c50-' . \Illuminate\Support\Str::random(8) . '.json'));
        $this->beforeApplicationDestroyed(fn () => is_file($file) ? unlink($file) : null);
        ReadingStop::stop($this->owner, 'شكوى بعد النسخة');
        DB::table(Sites::TABLE)->where('host', 'example.com')->update(['standing' => 'closed']);
        DB::table(DayLimits::OF_COMPANIES)->update(['a_day' => 1]);
        $this->assertSame(0, \Illuminate\Support\Facades\Artisan::call('hub:import', ['file' => $file]));
        $this->assertSame('شكوى بعد النسخة', ReadingStop::standing()?->why);
        $this->assertTrue(Sites::closed('example.com'));
        $this->assertSame(1, DayLimits::company($c->id));
    }

    /** نُشرت الشيفرةُ ولم تُرحَّل القاعدة: يُقرأ كما كان */
    public function test_it_reads_as_before_until_the_tables_exist(): void
    {
        $this->ok();
        foreach ([ReadingStop::TABLE, Sites::TABLE, DayLimits::TABLE, DayLimits::OF_COMPANIES] as $t) Schema::drop($t);
        \App\Support\Platform\SchemaCache::flush();
        $this->assertTrue($this->visit('https://out.example.com/')['ok']);
        $this->assertSame(0, DayLimits::prune());
        $this->actingAs($this->owner)->get(route('outside.index'))->assertNotFound();
    }

    /** @return list<WatchedPage> خمسُ صفحاتٍ من موقعٍ واحد، قُرئت مرّةً */
    private function five(): array
    {
        $this->bootPages();
        $out = [];
        foreach (range(1, 5) as $i) {
            $this->web["https://rival.example.test/p{$i}"] = self::html(["باقة رقم {$i} بسعر 20 د.ك شهرياً لكل المشتركين الجدد"]);
            $p = PageDesk::add($this->rep, (string) $this->co->id, ['url' => "https://rival.example.test/p{$i}", 'name' => "ص{$i}", 'rival' => $this->rival->id]);
            $this->assertSame('first', PageWatch::look($p->id));
            $out[] = $p;
        }

        return $out;
    }

    private function rounds(int $hours): void
    {
        for ($h = 0; $h < $hours; $h++) { $this->artisan('hub:page-watch')->assertExitCode(0); $this->travel(1)->hours(); }
    }

    /** موقعٌ يطلب يوماً بين المحاولات لا يُطلب، ويُقال عن صفحاته الخمسِ كلِّها */
    public function test_a_site_that_asks_us_away_is_left_and_still_told(): void
    {
        $this->five();
        foreach (range(1, 5) as $i) $this->web["https://rival.example.test/p{$i}"] = [503, '', ['Retry-After' => '86400']];
        $this->travel(25)->hours();
        $n = count($this->asked);
        $this->rounds(48);
        $this->assertCount(5, $this->alerts('market:unread:%'));
        $this->assertLessThanOrEqual(4, count(array_filter(array_slice($this->asked, $n), fn ($u) => ! str_ends_with($u, 'robots.txt'))), 'طلب يوماً فلا يُسأل كلَّ ساعة');
    }

    /** صفحةٌ معطّلةٌ في الموقع لا تمنع أخواتها من موعدها */
    public function test_a_broken_page_does_not_hold_the_others_of_its_site(): void
    {
        $p = $this->five();
        foreach (range(1, 4) as $i) $this->web["https://rival.example.test/p{$i}"] = [500, '', []];
        for ($d = 0; $d < 6; $d++) {
            $this->travel(1)->days();
            $this->travel(1)->hours();
            for ($i = 0; $i < 12; $i++) Sites::wentWrong('rival.example.test');   // تعثّر مراراً في غير هذه الصفحة: راحتُه يوم
            $this->assertTrue(Sites::rests('rival.example.test'));
            $this->artisan('hub:page-watch')->assertExitCode(0);
            $this->assertSame(now()->toDateString(), $p[4]->refresh()->read_at?->toDateString(), "اليوم {$d}");
        }
    }

    public function test_a_day_between_requests_does_not_starve_the_pages_of_a_site(): void
    {
        $p = $this->five();
        $this->web['https://rival.example.test/robots.txt'] = [200, "User-agent: *\nCrawl-delay: 86400", ['Content-Type' => 'text/plain']];
        $this->travel(25)->hours();
        $this->rounds(12);
        foreach ($p as $x) $this->assertTrue($x->refresh()->read_at?->gt(now()->subHours(13)), $x->name);
    }

    public function test_a_page_that_is_late_says_since_when_and_why(): void
    {
        $p = $this->five()[0];
        $this->assertStringContainsString('كما هي منذ', $this->shown($p)['said']);
        $this->travel(5)->days();
        $this->assertStringContainsString('مع أن موعدَها فات', $this->shown($p)['said']);
        DB::table(Sites::TABLE)->where('host', 'rival.example.test')->update(['standing' => 'closed']);
        $said = $this->shown($p)['said'];
        $this->assertStringContainsString(Manners::OURS[Manners::CLOSED], $said);
        $this->assertStringContainsString((string) $p->refresh()->read_at?->toDateString(), $said);
        $this->assertStringNotContainsString('كما هي منذ', $said);
    }

    public function test_robots_is_obeyed_whatever_its_encoding(): void
    {
        $t = "User-agent: *\nDisallow: /private";
        foreach (["\xEF\xBB\xBF" . $t, "\xEF\xBB\xBF\xEF\xBB\xBF" . $t, "\xFF\xFE" . mb_convert_encoding($t, 'UTF-16LE'), "\xFE\xFF" . mb_convert_encoding($t, 'UTF-16BE'), str_replace("\n", "\r", $t)] as $i => $x) $this->assertFalse(RobotsRules::of($x, 'X/1')->allows('https://a.test/private/x'), (string) $i);
    }

    public function test_every_button_before_the_migrations_answers_without_an_error(): void
    {
        foreach (['outside_stops', 'outside_hosts', 'outside_counts', 'outside_company_limits'] as $t) \Illuminate\Support\Facades\Schema::dropIfExists($t);
        \App\Support\Platform\SchemaCache::flush();
        $c = Company::create(['name_ar' => 'ج']);
        foreach (['stop' => ['why' => 'x'], 'go' => [], 'site' => ['host' => 'a.com', 'standing' => 'closed', 'why' => 'x'], 'limit' => ['company' => $c->id, 'a_day' => 5]] as $to => $d) $this->actingAs($this->owner)->post(route("outside.{$to}"), $d)->assertNotFound();
    }
}
