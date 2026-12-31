<?php

namespace Tests\Feature\Sources;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use App\Support\Security\PublicAddress;
use App\Support\Sources\Odoo\OdooAddress;
use App\Support\Sources\Odoo\OdooFailure;
use App\Support\Sources\Odoo\PrivateRoute;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ServesForReal;
use Tests\TestCase;

/**
 * **عناوينُ أودو على حارسٍ واحد**: حالاتُ Premier كلُّها على `hub_outbound_ok`، والعنوانُ المفحوص هو المستعمل.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Unit/Odoo/{HostGuardIpRangeTest,HostPinningTest}.php و Unit/Support/PublicAddressTest.php
 * و Feature/Platform/OutgoingConnectionTest.php
 */
class OdooAddressTest extends TestCase
{
    use ServesForReal;

    /** ما لا يُطلب أبداً، وكلُّ واحدٍ منها بأربع كتاباتٍ تبلغ المضيفَ نفسَه */
    private const NOT_PUBLIC_V4 = ['127.0.0.1', '127.255.255.254', '10.0.0.5', '172.16.0.1', '172.31.255.255', '192.168.1.1', '169.254.169.254', '169.254.0.1', '100.64.0.1', '100.100.100.200', '168.63.129.16',
        '0.0.0.0', '192.0.0.1', '192.0.0.8', '198.18.0.1', '198.19.255.255', '224.0.0.1', '240.0.0.1', '255.255.255.255', '192.88.99.1', '192.0.2.1', '198.51.100.7', '203.0.113.9'];

    private const NOT_PUBLIC_V6 = ['::1', '::', 'fd00::1', 'fc00::1', 'fe80::1', 'fec0::1', 'ff02::1', '2001:db8::1', '2001:2::1', '100::1', '3fff::1', 'fd00:ec2::254', '::127.0.0.1', '::10.0.0.1',
        '::ffff:7f00:1', '::ffff:0:10.0.0.5', '64:ff9b::a9fe:a9fe', '2002:7f00:1::1', '2002:808:808::1', '2001:0:808:808::f5ff:fffe', '64:ff9b:1::a9fe:a9fe', '2606:4700::5efe:10.0.0.1', '2606:4700::200:5efe:192.168.1.1',
        '4000::1', '5f00::1', '1::1'];

    private const PUBLIC = ['8.8.8.8', '1.1.1.1', '93.184.216.34', '11.0.0.1', '100.63.255.255', '100.128.0.1', '172.15.0.1', '172.32.0.1', '192.0.1.1', '223.255.255.255', '198.51.101.1', '192.88.100.1',
        '2606:4700:4700::1111', '2a00:1450::1', '::ffff:8.8.8.8', '64:ff9b::8.8.8.8', '64:ff9b::808:808', '2606:4700::5efe:8.8.8.8'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        Http::fake(['*' => Http::response(['jsonrpc' => '2.0', 'result' => 7])]);
    }

    private function url(string $ip): string
    {
        return 'https://' . (str_contains($ip, ':') ? '[' . $ip . ']' : $ip) . '/';
    }

    private function server(string $url): OdooConnection
    {
        return OdooConnection::query()->create(['name' => 'أودو', 'url' => $url, 'db' => 'd', 'username' => 'r@example.test', 'key_cipher' => 'k', 'active' => true]);
    }

    /** يحاول النداءَ بعميل أودو نفسِه */
    private function whyRefused(OdooConnection $c): string
    {
        try {
            Odoo::for($c)->serverVersion();
        } catch (OdooFailure $e) {
            $this->assertSame(OdooFailure::TRANSPORT, $e->kind);

            return $e->getMessage();
        }

        return '';
    }

    public function test_كل_ما_ليس_من_الإنترنت_مرفوض_بكل_كتاباته_عند_الحفظ_وعند_النداء(): void
    {
        $all = self::NOT_PUBLIC_V6;
        foreach (self::NOT_PUBLIC_V4 as $ip) array_push($all, $ip, '::ffff:' . $ip, '0:0:0:0:0:ffff:' . $ip, '64:ff9b::' . $ip);
        $this->assertCount(118, $all);
        $c = $this->server('https://erp.example.com');
        foreach ($all as $ip) {
            $this->assertFalse(PublicAddress::is($ip), $ip);
            // عنواناً حرفيّاً في الرابط، ثم جواباً من DNS لاسمٍ عامِّ الشكل
            $gate = hub_outbound_ok($this->url($ip));
            $this->assertFalse($gate['ok'], $ip);
            $this->assertStringContainsString('عنوان داخلي أو محجوز', $gate['why'], $ip);
            $this->app->instance('hub.dns', fn (string $h) => [$ip]);
            $this->assertFalse(hub_outbound_ok('https://erp.example.com/')['ok'], $ip);
            foreach ([$this->url($ip), 'https://erp.example.com'] as $url) {
                $this->assertNotNull(OdooAddress::whyNotSave('', $url), 'حُفظ ' . $url . ' ⇒ ' . $ip);
                $this->assertFalse(OdooAddress::way($c->id, $url)['ok'], 'نودي ' . $url . ' ⇒ ' . $ip);
            }
            $this->assertStringContainsString('رابط أودو مرفوض', $this->whyRefused($c), $ip);
        }
        Http::assertNothingSent();

        // وما ليس عنواناً أصلاً، ولو قرأه غيرُنا عنواناً: يُحَلّ، ويُحكم على ما حُلّ إليه
        foreach (['', 'odoo.example.test', '127.1', '0x7f000001', '2130706433', '10.0.0.1/8', 'fe80::1%eth0'] as $odd) $this->assertFalse(PublicAddress::is($odd), $odd);
        $this->app->instance('hub.dns', fn (string $h) => gethostbynamel($h));
        foreach (['127.1', '2130706433'] as $odd) $this->assertFalse(hub_outbound_ok('https://' . $odd . '/')['ok'], $odd);
    }

    public function test_العامُّ_ما_زال_يُقبل_وللعنوان_كتابةٌ_واحدة(): void
    {
        foreach (self::PUBLIC as $ip) {
            $this->assertTrue(PublicAddress::is($ip), $ip);
            $this->app->instance('hub.dns', fn (string $h) => [$ip]);
            foreach ([$this->url($ip), 'https://erp.example.com/'] as $url) {
                $this->assertTrue(hub_outbound_ok($url)['ok'], $url);
                $this->assertNull(OdooAddress::whyNotSave('', $url), $url);
                $this->assertTrue(OdooAddress::way('x', $url)['ok'], $url);
            }
        }
        $this->assertSame(['10.0.0.5', '10.0.0.5', 'fd00::5', '::1', null], array_map(PublicAddress::plain(...), ['::ffff:a00:5', '10.0.0.5', '[FD00:0:0::0005]', '::1', 'erp.example.test']));
        foreach ([['10.20.31.255', '10.20.16.0/20', true], ['10.20.32.0', '10.20.16.0/20', false], ['fd00::ff', 'fd00::/120', true], ['fd00::1:0', 'fd00::/120', false],
            ['10.0.0.1', 'fd00::/8', false], ['10.0.0.1', '10.0.0.0', false], ['10.0.0.1', '10.0.0.0/64', false]] as [$ip, $range, $in]) $this->assertSame($in, PublicAddress::isWithin($ip, $range), $ip . ' ' . $range);
    }

    /** اسمٌ يؤدّي إلى عامٍّ حين يُفحص وإلى بيانات السحابة حين يُتّصل: الاتصالُ مربوطٌ بما فُحص، والاسمُ يُسأل مرّةً لكلِّ نداء */
    public function test_الطلب_يذهب_إلى_العنوان_المفحوص_لا_إلى_ما_يقوله_DNS_بعده(): void
    {
        $answers = [['8.8.8.8', '1.1.1.1'], ['169.254.169.254']];
        $asked = 0;
        $this->app->instance('hub.dns', function (string $h) use (&$answers, &$asked) {
            $asked++;

            return array_shift($answers) ?? [];
        });
        $sent = [];
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(function ($request, array $options) use (&$sent) {
            $sent[] = $options;

            return Http::response(['jsonrpc' => '2.0', 'result' => ['server_version' => '17.0']]);
        });
        $odoo = Odoo::for($this->server('https://erp.example.com:8443'));
        $odoo->serverVersion();
        $this->assertSame(1, $asked);
        $this->assertSame([CURLOPT_RESOLVE => ['erp.example.com:8443:8.8.8.8']], $sent[0]['curl']);
        // ولا توجيهَ يُتبع، ولا وسيطَ من بيئة الخادم يحلّ الاسمَ عنّا، والشهادةُ تُفحص
        $this->assertSame([false, '', true], [$sent[0]['allow_redirects'], $sent[0]['proxy'], $sent[0]['verify']]);
        try {
            $odoo->serverVersion();
            $this->fail('نودي ما صار يؤدّي إلى الداخل');
        } catch (OdooFailure $e) {
            $this->assertStringContainsString('169.254.169.254', $e->getMessage());
        }
        $this->assertCount(1, $sent);
    }

    public function test_واحدٌ_داخليٌّ_بين_عامّة_واسمٌ_بلا_جواب_يُرفضان(): void
    {
        $c = $this->server('https://erp.example.com');
        foreach ([[['8.8.8.8', '10.0.0.5'], '10.0.0.5'], [[], 'تعذّر تحليل اسم المضيف']] as [$answer, $why]) {
            $this->app->instance('hub.dns', fn (string $h) => $answer);
            $this->assertStringContainsString($why, $this->whyRefused($c));
            $this->assertStringContainsString($why, (string) OdooAddress::whyNotSave('', 'https://erp.example.com'));
            // ولا يُسجَّل له طلبُ إذن: ليس كلُّه داخل شبكةٍ خاصة
            $this->assertNotNull(OdooAddress::refusal('https://erp.example.com', true));
        }
        Http::assertNothingSent();
    }

    public function test_اسمُ_مستخدمٍ_في_الرابط_ومخطَّطٌ_آخر_يُرفضان_ولا_يُعرض_ما_فيه(): void
    {
        foreach (['https://admin:s3cret-pw@erp.example.com', 'https://admin@erp.example.com', 'ftp://erp.example.com', 'file:///etc/passwd', 'gopher://erp.example.com', 'erp.example.com'] as $url) {
            $why = OdooAddress::whyNotSave('', $url);
            $this->assertNotNull($why, $url);
            $this->assertStringNotContainsString('s3cret-pw', $why);
        }
        // وقديمٌ فيه كلمةُ مرور يُرفض نداؤه بسببه، ولا تظهر في شاشته
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        $why = $this->whyRefused($this->server('https://admin:s3cret-pw@old.example.com'));
        $this->assertStringContainsString('اسمُ مستخدمٍ أو كلمةُ مرور', $why);
        $this->assertStringNotContainsString('s3cret-pw', $why);
        Http::assertNothingSent();
        $page = $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk()->assertSee('https://…@old.example.com')->assertSee('رابطُه مرفوض');
        $this->assertStringNotContainsString('s3cret-pw', (string) preg_replace('/<input class="inp ltr" name="url"[^>]*>/', '', (string) $page->getContent()));
        $this->assertSame('https://…@old.example.com/x?a=b@c', OdooAddress::shown('https://admin:s3cret-pw@old.example.com/x?a=b@c'));
    }

    /** ما بعد `?` و`#` لا يقرؤه أودو من المسار: `…/json/2/mail.mail/unlink?x=` يجعل كلَّ قراءةٍ حذفاً. يُرفض عند الحفظ، والقائمُ منه عند النداء، والعنوانُ يُركَّب من أجزائه */
    public function test_ما_ليس_من_عنوان_الخادم_في_الرابط_يُرفض_عند_الحفظ_وعند_النداء(): void
    {
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        $writes = 'https://erp.example.com/json/2/mail.mail/unlink';
        $all = [$writes . '?x=', $writes . '?', $writes . '#', $writes . '#x', $writes . '%3Fx=', $writes . '%23', $writes . "\n/x", $writes . ' HTTP/1.1', $writes . '\\', 'https://a\\@erp.example.com', 'https://@erp.example.com', 'https://erp.example.com:0'];
        foreach (['0', '1'] as $anywhere) {
            $this->hubSetting('monitor.allow_private', $anywhere);
            foreach ($all as $url) {
                $this->assertStringContainsString('رُفض الرابط', (string) OdooAddress::whyNotSave('', $url), $url);
                $this->assertNotNull(PrivateRoute::whyNotAsk($url), $url);
                foreach ([null, Odoo::JSON2] as $protocol) {
                    $c = $this->server($url);
                    $c->forceFill(['protocol' => $protocol])->save();
                    $this->assertStringContainsString('رابط أودو مرفوض', $this->whyRefused($c), $url);
                }
            }
        }
        Http::assertNothingSent();
        // فراغٌ في آخره من لصقٍ ليس منه
        $this->assertNull(OdooAddress::whyNotSave('', " https://erp.example.com/odoo \n"));

        // والحارسُ الثاني وحدَه يكفي: لا يبقى ممّا بعد المسار شيء، والطريقةُ آخرُ ما فيه
        foreach ([[$writes . '?x=', $writes], [$writes . '#', $writes], ['HTTPS://admin:pw@Erp.example.com:8443/odoo/?a#b', 'https://Erp.example.com:8443/odoo'], [' https://erp.example.com/ ', 'https://erp.example.com']] as [$url, $base]) {
            $this->assertSame($base . '/json/2/res.users/read', OdooAddress::at($url, '/json/2/res.users/read'));
        }
    }

    public function test_كلُّ_فرقٍ_في_الرابط_تبديلٌ_إلا_ما_لا_يغيّر_الوجهة(): void
    {
        foreach (['https://Erp.example.com', 'HTTPS://erp.example.com/', 'https://erp.example.com:443', ' https://erp.example.com '] as $same) $this->assertTrue(OdooAddress::same('https://erp.example.com', $same), $same);
        foreach (['http://erp.example.com', 'https://erp.example.net', 'https://erp.example.com:8443', 'https://erp.example.com/odoo', 'https://a@erp.example.com', 'https://a:b@erp.example.com',
            'https://erp.example.com?x=', 'https://erp.example.com?', 'https://erp.example.com#', 'https://erp.example.com#x'] as $other) $this->assertFalse(OdooAddress::same('https://erp.example.com', $other), $other);
        $this->assertFalse(OdooAddress::same('https://a:b@erp.example.com', 'https://a:c@erp.example.com'));
    }

    /** المفتاحُ العامّ يفتح الداخلَ لكلِّ شيءٍ كما كان، ولا يفتح لأودو ما تقول به السحابةُ أسرارَها */
    public function test_بيانات_السحابة_لا_يفتحها_المفتاح_العام(): void
    {
        $this->hubSetting('monitor.allow_private', '1');
        $c = $this->server('https://erp.example.com');
        foreach (['169.254.169.254', '168.63.129.16', '100.100.100.200', '192.0.0.192', '169.254.170.2', 'fd00:ec2::254', 'fd20:ce::254', 'fd00:c1::a9fe:a9fe', 'fe80::a9fe:a9fe',
            // وIPv4 مغلَّفاً في IPv6 بكلِّ ما يبلغه: مُطابَقاً ومُترجَماً وفي نفق
            '::ffff:169.254.169.254', '::ffff:0:a9fe:a9fe', '64:ff9b::a9fe:a9fe', '64:ff9b:1::a9fe:a9fe', '2002:a9fe:a9fe::1', '2001:0:a9fe:a9fe::1', '2606:4700::5efe:169.254.169.254', '2606:4700::200:5efe:168.63.129.16'] as $ip) {
            $this->app->instance('hub.dns', fn (string $h) => [$ip]);
            $this->assertStringContainsString('ولا يُفتح بأيِّ إذن', (string) OdooAddress::whyNotSave('', $this->url($ip)), $ip);
            $this->assertStringContainsString('ولا يُفتح بأيِّ إذن', $this->whyRefused($c), $ip);
        }
        // وعنوانٌ منها بين عناوينَ سليمة، واسمٌ لم يُعرف عنوانُه فلم يُفحص
        $this->app->instance('hub.dns', fn (string $h) => ['10.0.0.5', '169.254.169.254']);
        $this->assertStringContainsString('ولا يُفتح بأيِّ إذن', $this->whyRefused($c));
        $this->app->instance('hub.dns', fn (string $h) => []);
        $this->assertStringContainsString('تعذّر تحليل اسم المضيف', $this->whyRefused($c));
        Http::assertNothingSent();
        $this->app->instance('hub.dns', fn (string $h) => ['10.0.0.5']);
        $this->assertSame('', $this->whyRefused($c));
        $this->assertNull(OdooAddress::whyNotSave('', 'http://10.0.0.5:8069'));
    }

    /** ومع المفتاح العامّ يُثبَّت الاتصالُ على العنوان الذي فُحص، IPv4 كان أو IPv6 */
    public function test_مع_المفتاح_العام_يُثبَّت_ما_فُحص(): void
    {
        $this->hubSetting('monitor.allow_private', '1');
        foreach ([[['10.0.0.5', '10.0.0.6'], '10.0.0.5'], [['fd12::5'], 'fd12::5'], [['::ffff:10.0.0.7'], '10.0.0.7'], [['2606:4700::5efe:8.8.8.8'], '2606:4700:0:0:0:5efe:808:808']] as [$answer, $pin]) {
            $this->app->instance('hub.dns', fn (string $h) => $answer);
            $way = OdooAddress::way('x', 'https://erp.example.com');
            $this->assertTrue($way['ok']);
            $this->assertSame(PublicAddress::plain($pin), $way['ip']);
            $this->assertSame([CURLOPT_RESOLVE => ['erp.example.com:443:' . $way['ip']]], hub_resolve_pin('https://erp.example.com', $way['ip']));
        }
    }

    public function test_الاتصال_الخارجي_المطفأ_يوقف_كل_شيء(): void
    {
        config(['hub.outbound' => 'off']);
        $this->hubSetting('monitor.allow_private', '1');
        $this->assertStringContainsString('HUB_OUTBOUND=off', $this->whyRefused($this->server('https://erp.example.com')));
        Http::assertNothingSent();
    }

    /* ───────────── على السلك ───────────── */

    /** اسمٌ لا يعرفه DNS أصلاً يُبلَغ: الاتصالُ إلى العنوان المفحوص، والخادمُ يُنادى باسمه، والوسيطُ في بيئة الخادم لا يُسأل */
    public function test_على_السلك_العنوانُ_المفحوص_هو_المستعمل_والوسيطُ_لا_يُسأل(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        $port = $this->serving('{"jsonrpc":"2.0","result":{"server_version":"17.0"}}');
        $proxy = $this->serving('{"jsonrpc":"2.0","result":{"server_version":"الوسيط"}}');
        $this->hubSetting('monitor.allow_private', '1');
        $this->app->instance('hub.dns', fn (string $h) => ['127.0.0.1']);
        $c = $this->server("http://no-such-name.example.test:{$port}");
        $was = [getenv('http_proxy'), getenv('all_proxy')];
        putenv("http_proxy=http://127.0.0.1:{$proxy}");
        putenv("all_proxy=http://127.0.0.1:{$proxy}");
        try {
            $this->assertSame('17.0', Odoo::for($c)->serverVersion());
        } finally {
            foreach (['http_proxy', 'all_proxy'] as $i => $name) putenv($was[$i] === false ? $name : $name . '=' . $was[$i]);
        }
        $this->assertStringContainsString("Host: no-such-name.example.test:{$port}", $this->heard($port));
        $this->assertStringContainsString('User-Agent: LynomiaHub/1.0 (read-only)', $this->heard($port));
        $this->assertSame('', $this->heard($proxy));
    }

    /** خادمٌ يردّ بتوجيهٍ إلى مكانٍ آخر: لا يُتبع، ولا يصل المفتاحُ إلى حيث وجّه */
    public function test_على_السلك_التوجيهُ_لا_يُتبع(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        $elsewhere = $this->serving('{"jsonrpc":"2.0","result":7}');
        $port = $this->serving('', null, "HTTP/1.1 307 Temporary Redirect\r\nLocation: http://127.0.0.1:{$elsewhere}/jsonrpc");
        $this->hubSetting('monitor.allow_private', '1');
        $this->app->instance('hub.dns', fn (string $h) => ['127.0.0.1']);
        try {
            Odoo::for($this->server("http://erp.example.test:{$port}"))->login();
            $this->fail('عُدّ التوجيهُ دخولاً');
        } catch (OdooFailure $e) {
            $this->assertSame(OdooFailure::NOT_ODOO, $e->kind);
        }
        $this->assertStringContainsString('/jsonrpc', $this->heard($port));
        $this->assertSame('', $this->heard($elsewhere));
    }

    /** ردٌّ بلا سقفٍ يملأ الذاكرةَ فتسقط العمليّةُ بلا سبب: يُوقَف وهو يصل، ومضغوطُه يُعدّ بعد فكّه، ويُقال ما العمل */
    public function test_على_السلك_ردٌّ_ضخم_يُوقَف_ويُقال_سببه(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        $this->hubSetting('monitor.allow_private', '1');
        $this->app->instance('hub.dns', fn (string $h) => ['127.0.0.1']);
        $big = '{"jsonrpc":"2.0","result":"' . str_repeat('x', 48 * 1024 * 1024) . '"}';
        $plain = $this->serving($big);
        $packed = $this->serving((string) gzencode($big), null, "HTTP/1.1 200 OK\r\nContent-Encoding: gzip");
        unset($big);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        foreach ([$plain, $packed] as $port) {
            try {
                Odoo::for($this->server("http://erp.example.test:{$port}"))->serverVersion();
                $this->fail('قُرئ الردُّ كلُّه');
            } catch (OdooFailure $e) {
                $this->assertSame(OdooFailure::REJECTED, $e->kind);
                $this->assertStringContainsString('أكبرُ من 16 ميغابايت', $e->getMessage());
                $this->assertStringContainsString('سجلاتٌ في الصفحة', $e->getMessage());
            }
        }
        $this->assertLessThan(40 * 1024 * 1024, $this->sent($plain), 'وصل الردُّ كلُّه قبل أن يُوقف');
        $this->assertLessThan(16 * 1024 * 1024, memory_get_peak_usage() - $before, 'حُمل الردُّ في الذاكرة');
        // وما دون السقف يُقرأ كما هو
        $port = $this->serving('{"jsonrpc":"2.0","result":{"server_version":"17.0","pad":"' . str_repeat('x', 3 * 1024 * 1024) . '"}}');
        $this->assertSame('17.0', Odoo::for($this->server("http://erp.example.test:{$port}"))->serverVersion());
    }

    /** شهادةٌ لا يعرفها أحد: لا يُرسل المفتاحُ أصلاً، ويُقال السبب */
    public function test_على_السلك_شهادةٌ_غيرُ_موثوقة_لا_يصلها_المفتاح(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        [$ca, $caKey] = $this->authority();
        $port = $this->serving('{"jsonrpc":"2.0","result":7}', $this->certificate('erp.company.example', $ca, $caKey));
        $this->hubSetting('monitor.allow_private', '1');
        $this->app->instance('hub.dns', fn (string $h) => ['127.0.0.1']);
        try {
            Odoo::for($this->server("https://erp.company.example:{$port}"))->login();
            $this->fail('قُبلت شهادةٌ لا يعرفها أحد');
        } catch (OdooFailure $e) {
            $this->assertStringContainsString('شهادةُ خادم أودو لم تُقبل', $e->getMessage());
            $this->assertStringContainsString('لم يُرسل المفتاح', $e->getMessage());
        }
        $this->assertSame('', $this->heard($port));
    }
}
