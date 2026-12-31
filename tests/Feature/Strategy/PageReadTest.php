<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\WatchedPage;
use App\Support\Ai\Sources\RobotsRules;
use App\Support\Ai\Sources\SiteReader;
use App\Support\Insights\Strategy\Market\PageAddress;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PageLines;
use App\Support\Insights\Strategy\Market\PageLook;
use App\Support\Platform\WebHost;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** عنوانٌ كتبه إنسان: ما يُقبل منه، وما لا يُقرأ منه ولو طُلب */
class PageReadTest extends TestCase
{
    use PageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
    }

    private function look(string $url = self::PAGE): string
    {
        Cache::flush();
        $this->asked = [];

        return PageLook::at($url, null)->state;
    }

    public function test_ما_لا_يُقبل_عنواناً(): void
    {
        foreach (['' => 'https', 'javascript:alert(1)' => 'https', 'file:///etc/passwd' => 'https', 'ftp://a.example.test/x' => 'https', 'https://u:p@rival.example.test/' => 'كلمةُ مرور', 'https://rival.example.test:8443/' => 'منفذ', 'https://localhost/x' => 'نطاق', 'https://127.0.0.1/' => 'نطاق', 'https://[::1]/' => 'نطاق', 'https://2130706433/' => 'نطاق', 'https://10.1/' => 'نطاق'] as $bad => $why) {
            $e = null;
            try {
                PageDesk::add($this->rep, (string) $this->co->id, ['url' => (string) $bad, 'name' => 'س']);
            } catch (ValidationException $e) {
            }
            $this->assertStringContainsString($why, (string) ($e?->errors()['url'][0] ?? 'قُبل'), (string) $bad);
        }
        $this->assertSame([0, []], [WatchedPage::count(), $this->asked]);
        // العنوانُ نفسُه مهما كُتب
        $key = fn (string $u) => PageAddress::of($u)->key ?? '';
        $this->assertCount(1, array_unique(array_map($key, ['https://rival.example.test/plans', 'rival.example.test/plans/', 'http://WWW.rival.example.test/plans?utm_source=x&fbclid=2', 'https://rival.example.test/plans#top'])));
        $this->assertNotSame($key('https://rival.example.test/plans'), $key('https://rival.example.test/plans?tab=2'));
        $this->assertNotSame($key('https://rival.example.test/plans'), $key('https://shop.rival.example.test/plans'));
        $this->assertSame($key('https://متجر.كويت/الأسعار'), $key('https://xn--pgbep1f.xn--pgb3cpi/%D8%A7%D9%84%D8%A3%D8%B3%D8%B9%D8%A7%D8%B1'));
        $this->assertSame(['example.com', 'xn--pgbep1f.xn--pgb3cpi', 'متجر.كويت', 'shop.example.com'], [WebHost::of('HTTPS://WWW.Example.com:443/a?b'), WebHost::of('www.متجر.كويت'), WebHost::human('xn--pgbep1f.xn--pgb3cpi'), WebHost::of('shop.example.com')]);
    }

    public function test_عنوانٌ_داخليٌّ_لا_يُطلب_ولو_أُجيز_لمراقبتنا(): void
    {
        $this->policy('monitor.allow_private', '1');
        foreach (['10.0.0.5', '169.254.169.254', '127.0.0.1', '100.64.0.9', '192.168.1.1'] as $ip) {
            $this->app->instance('hub.dns', fn () => [$ip]);
            $this->assertSame(['private', []], [$this->look(), $this->asked], $ip);
        }
        // ومن العناوين ما هو عامٌّ وما هو داخليّ لاسمٍ واحد
        $this->app->instance('hub.dns', fn () => ['93.184.216.34', '10.0.0.5']);
        $this->assertSame(['private', []], [$this->look(), $this->asked]);
        // تحويلٌ من صفحةٍ عامة إلى داخلنا
        $this->app->instance('hub.dns', fn (string $h) => [$h === 'www.rival.example.test' ? '10.0.0.5' : '93.184.216.34']);
        $this->web[self::PAGE] = [302, '', ['Location' => 'https://www.rival.example.test/plans']];
        $this->assertSame('private', $this->look());
        $this->assertNotContains('https://www.rival.example.test/plans', $this->asked);
        foreach (['http://rival.example.test:8080/x', 'https://169.254.169.254/latest'] as $to) {
            $this->web[self::PAGE] = [302, '', ['Location' => $to]];
            $this->assertContains($this->look(), ['private', 'elsewhere']);
            $this->assertNotContains($to, $this->asked);
        }
    }

    public function test_تحويلٌ_إلى_موقعٍ_آخر_لا_يُتبع(): void
    {
        $this->app->instance('hub.dns', fn () => ['93.184.216.34']);
        foreach (['https://other.example.test/plans', '//other.example.test/plans', 'https://rival.example.test.evil.test/plans'] as $to) {
            $this->web[self::PAGE] = [302, '', ['Location' => $to]];
            $this->assertSame('elsewhere', $this->look(), $to);
            $this->assertSame([], array_values(array_filter($this->asked, fn (string $u) => parse_url($u, PHP_URL_HOST) !== 'rival.example.test')), 'لا يُسأل الموقعُ الآخرُ عن شيء');
        }
    }

    public function test_الاتصالُ_مثبَّتٌ_على_العنوان_الذي_فُحص(): void
    {
        $this->app->instance('hub.dns', fn () => ['93.184.216.34']);
        $pins = [];
        Http::fake(function (Request $r, array $options) use (&$pins) {
            $pins[$r->url()] = [$options['curl'][CURLOPT_RESOLVE] ?? null, $options['allow_redirects'], isset($options['curl'][CURLOPT_XFERINFOFUNCTION]), $options['decode_content'] ?? true, $r->header('Accept-Encoding')[0] ?? ''];

            return Http::response(str_ends_with($r->url(), 'robots.txt') ? '' : self::html(['باقة النمو 45 د.ك شهرياً لكل متجر']), 200, ['Content-Type' => 'text/html']);
        });
        $this->look();
        $this->assertCount(2, $pins, 'قواعدُ الموقع ثم الصفحة');
        foreach ($pins as $of) $this->assertSame([['rival.example.test:443:93.184.216.34'], false, true, false, 'identity'], $of);
    }

    public function test_قواعدُ_الموقع_محترمة(): void
    {
        $robots = 'https://rival.example.test/robots.txt';
        foreach ([["User-agent: *\nDisallow: /", 'refused'], ["User-agent: *\nDisallow: /pl*ns$", 'refused'], ["User-agent: LynomiaHub-SiteReader\nDisallow: /plans\n\nUser-agent: *\nAllow: /", 'refused'], ["User-agent: *\nDisallow: /\nAllow: /plans", 'read'], ["User-agent: Other\nDisallow: /", 'read'], ["User-agent: *\nDisallow:", 'read'], ['<html>صفحة</html>', 'read']] as [$text, $state]) {
            $this->web[$robots] = [200, $text, ['Content-Type' => 'text/plain']];
            $this->assertSame($state, $this->look(), $text);
            $this->assertSame($state === 'read' ? [$robots, self::PAGE] : [$robots], $this->asked, 'ما مُنع لا يُطلب');
        }
        // ما تعذّرت قراءةُ قواعده لا يُقرأ، وما ليس عنده قواعدُ يُقرأ
        foreach ([[500, '', []], [403, '', []], [429, '', []], false, [302, '', ['Location' => 'https://other.example.test/robots.txt']]] as $bad) {
            $this->web[$robots] = $bad;
            $this->assertSame(['unsure', [$robots]], [$this->look(), $this->asked]);
        }
        $this->web[$robots] = [404, '', []];
        $this->assertSame('read', $this->look());
        // والقفزةُ إلى صفحةٍ ممنوعة لا تُقفز
        $this->web[$robots] = [200, "User-agent: *\nDisallow: /private", ['Content-Type' => 'text/plain']];
        $this->web[self::PAGE] = [301, '', ['Location' => '/private/plans']];
        $this->assertSame(['refused', [$robots, self::PAGE]], [$this->look(), $this->asked]);
        // قراءةُ مواقع مشاريعنا كما كانت: قواعدُ تعذّرت لا تمنع
        $this->assertNull(SiteReader::robots('https://nowhere.example.test/')->unread);
    }

    public function test_قواعدُ_الموقع_تُسأل_مرةً_لصفحاته(): void
    {
        $this->look();
        PageLook::at('https://rival.example.test/other', null);
        $this->assertCount(1, array_filter($this->asked, fn ($u) => str_ends_with($u, 'robots.txt')));
    }

    public function test_قراءةُ_robots_كما_يكتبها_الناس(): void
    {
        $ok = fn (string $text, string $path) => RobotsRules::of($text, SiteReader::UA)->allows('https://x.example.test' . $path);
        $this->assertSame([false, true, true, false, false, true, false], [
            $ok("user-agent: a\nuser-agent: *\ndisallow: /x # سرّي", '/x/1'), $ok("User-agent: *\nDisallow: /x/", '/x'), $ok("User-agent: *\nDisallow: /a\nAllow: /a/b", '/a/b/c'), $ok("User-agent: *\nDisallow: /*?s=", '/f?s=1'),
            $ok("User-agent: *\nDisallow: /%D8%B3", '/س/1'), $ok("User-agent: *\nDisallow: /x$", '/x1'), $ok("User-agent: *\nCrawl-delay: 5\nDisallow: /a*b*c", '/a1b2c3'),
        ]);
        $this->assertSame([[true, '/a'], [false, '/']], RobotsRules::from(RobotsRules::of("User-agent: *\nAllow: /a\nDisallow: /", SiteReader::UA)->kept())->rules);
    }

    public function test_حجمُها_وتحويلُها_وترميزُها(): void
    {
        $this->web[self::PAGE] = [200, self::html([str_repeat('كلام ', 500000)]), []];
        $this->assertSame('too_big', $this->look());
        $this->web[self::PAGE] = [200, (string) gzencode(str_repeat('a', 30 * 1024 * 1024)), ['Content-Encoding' => 'gzip']];
        $this->assertSame('too_big', $this->look());
        $this->web[self::PAGE] = [200, (string) gzencode(self::html(['باقة النمو 45 د.ك شهرياً لكل متجر'])), ['Content-Encoding' => 'gzip']];
        $this->assertSame('read', $this->look());
        foreach (range(1, 6) as $n) $this->web["https://rival.example.test/{$n}"] = [302, '', ['Location' => '/' . ($n + 1)]];
        $this->assertSame('failed', $this->look('https://rival.example.test/1'));
        $this->assertCount(5, $this->asked, 'أصلٌ وثلاثُ قفزاتٍ وقواعدُ الموقع');
        $this->web[self::PAGE] = [200, (string) iconv('UTF-8', 'windows-1256', self::html(['باقة النمو خمسة وأربعون ديناراً لكل متجر'])), ['Content-Type' => 'text/html; charset=windows-1256']];
        Cache::flush();
        $this->assertContains('باقة النمو خمسة وأربعون ديناراً لكل متجر', PageLook::at(self::PAGE, null)->lines);
        // تحويلٌ داخل الموقع يُذكر إلى أين، و`www` وحدَها ليست خبراً
        $this->web['https://rival.example.test/pricing'] = self::html(['باقة النمو 45 د.ك شهرياً لكل متجر']);
        $this->web[self::PAGE] = [301, '', ['Location' => '/pricing']];
        $this->assertSame('https://rival.example.test/pricing', PageLook::at(self::PAGE, null)->landed);
    }

    public function test_السطورُ_كما_يقرؤها_زائرُها(): void
    {
        $this->assertSame([], PageLines::of("آخر تحديث: 10:32\nLast updated 2026-07-01\n© 2026\nمنذ 3 ساعات\n12 يوليو 2026\nMay 5, 2026\n— • —"));
        $this->assertCount(4, PageLines::of("45 د.ك\nتحديث الباقات\n© 2026 متاجر الخليج\nالسعر 2026-07-01\n٤٥  د.ك"));
        $p = PageLines::of("أ\u{202E}ب\u{200B}ج", null);
        $this->assertSame('أبج', reset($p), 'رموزٌ خفيةٌ تقلب النصَّ لا تصل إلى الشاشة');
        $long = PageLines::of(str_repeat('كلامٌ ', 100) . 'السعر 45 ديناراً' . str_repeat(' ذيل', 100), 'السِّعر');
        $this->assertStringContainsString('السعر 45 ديناراً', (string) reset($long));
        $keys = array_map('strval', array_keys(PageLines::of("سطر أول\nسطر ثان")));
        $this->assertSame([$keys, []], [PageLines::unpack(PageLines::pack($keys)), PageLines::unpack('')]);
    }
}
