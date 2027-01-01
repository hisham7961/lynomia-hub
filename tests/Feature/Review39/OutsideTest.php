<?php

namespace Tests\Feature\Review39;

use App\Support\Ai\Sources\RobotsRules;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PageWatch;
use App\Support\Research\Rules\Manners;
use App\Support\Research\Rules\ReadingStop;
use App\Support\Research\Rules\Sites;
use App\Support\Research\Way\Door;
use App\Support\Platform\SchemaCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

class OutsideTest extends TestCase
{
    use PageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
        $this->travelTo('2027-03-01 10:00:00');
    }

    private function door(string $url): ?string
    {
        return Door::get($url, 'test', 'T/1', 5000, 5, 3, strange: true)['error'];
    }

    public function test_addresses_inside_are_refused_also_after_a_redirect(): void
    {
        $was = app()->bound('hub.dns') ? app('hub.dns') : null;
        app()->instance('hub.dns', fn ($h) => preg_match('/^[0-9][0-9a-fx.]*$/', $h) ? gethostbynamel($h) : ($was ? $was($h) : ['93.184.216.34']));   // أرقامٌ يقرؤها المُحلِّلُ الحقيقيّ
        $bad = ['http://127.0.0.1/', 'http://10.0.0.5/', 'http://192.168.1.1/', 'http://172.16.0.1/', 'http://169.254.169.254/latest/meta-data/', 'http://[::1]/', 'http://[fe80::1]/', 'http://[fc00::1]/', 'http://[::ffff:127.0.0.1]/', 'http://[64:ff9b::7f00:1]/', 'http://0.0.0.0/', 'http://100.64.0.1/', 'http://2130706433/', 'http://0x7f.1/', 'http://0177.0.0.1/', 'http://localhost/', 'http://example.com:8080/'];
        $open = [];
        foreach ($bad as $u) {
            if ($this->door($u) !== 'OUTBOUND_BLOCKED') $open[] = $u;
            $this->web['https://hop.example.test/x'] = [302, '', ['Location' => $u]];
            if ($this->door('https://hop.example.test/x') !== 'OUTBOUND_BLOCKED' && ! str_starts_with($u, 'ftp')) $open[] = '→' . $u;
        }
        $this->assertSame([], $open);
        $this->assertSame([], array_diff(array_unique($this->asked), ['https://hop.example.test/x']));
    }

    public function test_a_closed_site_is_closed_however_it_is_written(): void
    {
        DB::table(Sites::TABLE)->insert(['id' => (string) Str::uuid(), 'host' => 'example.com', 'standing' => 'closed']);
        foreach (['https://EXAMPLE.com/', 'https://example.com./', 'https://www.example.com:443/', 'https://u:p@example.com/'] as $u) $this->assertContains($this->door($u), [Manners::CLOSED, 'OUTBOUND_BLOCKED'], $u);
    }

    public function test_robots_that_starts_with_a_bom_is_obeyed(): void
    {
        $r = RobotsRules::of("\xEF\xBB\xBFUser-agent: *\nDisallow: /private", 'LynomiaHub-SiteReader/1.0');
        $this->assertFalse($r->allows('https://a.test/private/x'));
    }

    public function test_robots_longest_match_and_wildcards(): void
    {
        $r = RobotsRules::of("User-agent: *\nDisallow: /shop\nAllow: /shop/public$\nDisallow: /*.php\nAllow: /shop/open", 'X/1');
        $this->assertSame([false, true, false, false, true], array_map(fn ($p) => $r->allows('https://a.test' . $p), ['/shop/a', '/shop/public', '/shop/public/1', '/a.php?x=1', '/shop/open/z']));
    }

    /** أُوقفت القراءةُ أسبوعين: لا يُقال لصاحب الصفحة إنها «كما هي» ولا يُسكت عنه */
    public function test_a_page_not_read_for_our_own_reason_says_so(): void
    {
        $p = $this->watch();
        ReadingStop::stop($this->owner, 'شكوى');
        for ($i = 0; $i < 3; $i++) { $this->travel(5)->days(); $this->artisan('hub:page-watch'); }
        $said = $this->shown($p)['said'];
        $this->assertStringNotContainsString('كما هي منذ', $said, 'يقول «كما هي» عن صفحةٍ لم تُطلب منذ ١٥ يوماً: ' . $said);
    }

    /** قبل الدفعة: موقعٌ سقط تصل تنبيهاتُ صفحاته كلِّها بعد ١٨ ساعة (٦ ثم ١٢) */
    public function test_a_site_that_went_down_is_still_told_within_two_days(): void
    {
        $ids = [];
        foreach (range(1, 5) as $i) {
            $this->web["https://rival.example.test/p{$i}"] = self::html(["باقة رقم {$i} بسعر 20 د.ك شهرياً لكل المشتركين الجدد"]);
            $q = PageDesk::add($this->rep, (string) $this->co->id, ['url' => "https://rival.example.test/p{$i}", 'name' => "ص{$i}", 'rival' => $this->rival->id]);
            PageWatch::look($q->id);
            $ids[] = $q->id;
        }
        foreach (range(1, 5) as $i) $this->web["https://rival.example.test/p{$i}"] = [503, '', []];
        $this->travel(25)->hours();
        for ($h = 0; $h < 48; $h++) { $this->artisan('hub:page-watch'); $this->travel(1)->hours(); }
        $this->assertCount(5, $this->alerts('market:unread:%'), 'الموقعُ ساقطٌ منذ يومين');
    }

    public function test_code_before_the_migrations(): void
    {
        foreach (['outside_stops', 'outside_hosts', 'outside_counts', 'outside_company_limits', 'page_versions', 'page_facts', 'official_series', 'official_numbers'] as $t) Schema::dropIfExists($t);
        SchemaCache::flush();
        $this->actingAs($this->owner)->get(route('outside.index'))->assertNotFound();
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk();
        $this->assertContains(PageWatch::look(PageDesk::add($this->rep, (string) $this->co->id, ['url' => self::PAGE, 'name' => 'x', 'facts' => '1'])->id), ['first', 'same']);
        $this->artisan('hub:official-numbers')->assertExitCode(0);
        foreach ([['stop', ['why' => 'x']], ['go', []], ['site', ['host' => 'a.com', 'standing' => 'closed', 'why' => 'x']]] as [$do, $in]) $this->assertLessThan(500, $this->actingAs($this->owner)->post(route('outside.' . $do), $in)->status(), $do);
    }

    public function test_a_version_number_beyond_the_integers_is_not_an_error(): void
    {
        $p = $this->watch(['facts' => '1']);
        $this->assertSame(404, $this->actingAs($this->rep)->get("/market/pages/{$p->id}/text/99999999999999999999999")->status());
    }

    public function test_only_the_owner_reaches_the_switch(): void
    {
        foreach (['stop', 'go', 'site', 'limit'] as $do) $this->actingAs($this->rep)->post(route('outside.' . $do), ['why' => 'x', 'host' => 'a.com', 'standing' => 'closed', 'company' => $this->co->id])->assertForbidden();
        $this->actingAs($this->rep)->get(route('outside.index'))->assertForbidden();
    }
}
