<?php

namespace Tests\Feature;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use App\Support\Security\PublicAddress;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * **ما ليس من الإنترنت المفتوح لا يُطلَب** — والقائمةُ واحدةٌ في `PublicAddress`.
 *
 * رايتا PHP كانتا تُجيزان خوادمَ بياناتِ سحابتين ونطاقاتٍ محجوزة. والحُكمُ الآن على IPv6 كذلك،
 * وعلى ما يحمله من IPv4.
 */
class PublicAddressTest extends TestCase
{
    public static function refused(): array
    {
        return array_map(fn ($a) => [$a], [
            '100.100.100.200', '100.64.0.1', '100.127.255.255', '168.63.129.16', '192.0.0.1', '192.0.0.192', '198.18.0.1', '198.19.255.255',
            '192.0.2.5', '198.51.100.7', '203.0.113.9', '192.88.99.1', '224.0.0.1', '239.1.1.1', '240.0.0.1', '255.255.255.255',
            '0.0.0.0', '10.0.0.5', '127.0.0.1', '127.9.9.9', '169.254.169.254', '172.16.0.1', '172.31.255.1', '192.168.1.1',
            '::1', '::', '::ffff:127.0.0.1', '::ffff:100.100.100.200', '::ffff:0:10.0.0.1', '64:ff9b::a9fe:a9fe', '64:ff9b:1::1', '::7f00:1',
            'fc00::1', 'fd00:ec2::254', 'fe80::1', 'fec0::1', 'ff02::1', '2001:db8::1', '2002:7f00:1::', '2001::1', '100::1', '3fff::1',
            '4000::1', '2606:4700::5efe:10.0.0.1', '2606:4700::200:5efe:7f00:1', '[::1]', 'example.com', '',
        ]);
    }

    #[DataProvider('refused')]
    public function test_ما_ليس_عامّاً_يُرفض(string $ip): void
    {
        $this->assertFalse(PublicAddress::is($ip), $ip);
        $this->assertNotNull(PublicAddress::whyNot($ip));
        if (! str_contains($ip, ':')) {
            $this->app->instance('hub.dns', fn (string $h) => [$ip]);   // اسمٌ عامُّ الشكل يُحَلّ إليه
            $this->assertFalse(hub_outbound_ok('https://probe.example.com/x')['ok'], $ip);
        }
        if (filter_var(trim($ip, '[]'), FILTER_VALIDATE_IP)) {
            $url = 'http://' . (str_contains($ip, ':') ? '[' . trim($ip, '[]') . ']' : $ip) . '/latest';
            $gate = hub_outbound_ok($url);
            $this->assertFalse($gate['ok'], $url);
            $this->assertStringContainsString('عنوان داخلي أو محجوز', $gate['why']);
        }
    }

    public function test_العامُّ_يمرّ_وحدودُ_النطاقات_لا_تتّسع(): void
    {
        foreach (['93.184.216.34', '8.8.8.8', '100.63.255.255', '100.128.0.1', '168.63.129.17', '192.0.1.1', '198.17.255.255', '198.20.0.1',
                  '172.15.0.1', '172.32.0.1', '223.255.255.255', '2606:4700:4700::1111', '::ffff:8.8.8.8', '64:ff9b::808:808'] as $ip) {
            $this->assertNull(PublicAddress::whyNot($ip), $ip);
        }
        $this->assertSame('93.184.216.34', hub_outbound_ok('https://example.com/')['ip']);
        // واحدٌ داخليٌّ بين أجوبةٍ عامّة يُسقط الوجهة
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34', '168.63.129.16']);
        $this->assertFalse(hub_outbound_ok('https://example.com/')['ok']);
        // وعنوانُ IPv6 حرفيٌّ لا اسمَ فيه يُثبَّت
        $this->assertSame([], hub_resolve_pin('https://[2606:4700:4700::1111]/', '2606:4700:4700::1111'));
    }

    public function test_السماحُ_بالخاصّ_يبقى_كما_هو(): void
    {
        $this->seedCore();
        $this->artisan('hub:set', ['key' => 'monitor.allow_private', 'value' => '1']);
        $this->assertTrue(hub_outbound_ok('http://100.100.100.200/')['ok']);
    }

    /** قرارُ المالك (الجرد، ق٦): https وحدَه للاتصالات الجديدة، والقائمةُ تُنبَّه ولا تُقطع */
    public function test_أودو_بلا_تشفيرٍ_إلى_الإنترنت_يُرفض_جديدُه_ويُحذَّر_من_قائمه_ولا_يُقطع(): void
    {
        $this->seedCore();
        $body = ['name' => 'أودو', 'db' => 'd', 'username' => 'ro@x.com', 'key' => 'k-123'];
        $url = '/admin/integrations/odoo';
        $clear = 'http://erp.example.com:8069';

        // جديدٌ من الأبواب الثلاثة: لا يُحفظ منه شيء
        $this->actingAs($this->owner)->post($url, $body + ['url' => $clear])->assertSessionHasErrors('url');
        $this->assertSame(0, OdooConnection::query()->count());
        $this->post(route('integrations.odoo.defaults'), $body + ['url' => $clear])->assertSessionHasErrors('url');
        $this->post(route('settings.update'), ['odoo_url' => $clear, 'odoo_db' => 'd', 'odoo_user' => 'ro@x.com', 'odoo_key' => 'k-2'])->assertSessionHasErrors();
        $this->assertSame('', (string) setting('odoo.url', ''));

        // والقائمُ من قبل: تحذيرُه في شاشته، وما زال يعمل، ويُعدَّل ما سوى رابطِه
        $c = OdooConnection::query()->create(['name' => 'قديم', 'url' => $clear, 'db' => 'd', 'username' => 'ro@x.com', 'key_cipher' => 'k-123', 'active' => true]);
        $this->get($url)->assertOk()->assertSee('مكشوفَين');
        Http::fake(['erp.example.com*' => Http::response(['result' => ['server_version' => '17.0']], 200)]);
        Odoo::for($c->id)->serverVersion();
        Http::assertSentCount(1);
        $this->put($url . '/' . $c->id, ['name' => 'اسمٌ آخر', 'key' => ''] + $body + ['url' => $clear])->assertSessionHas('ok')->assertSessionHas('warn', Odoo::KEY_IN_CLEAR);

        $this->put($url . '/' . $c->id, ['key' => ''] + $body + ['url' => 'http://erp2.example.com'])->assertSessionHasErrors('url');
        $this->assertSame($clear, $c->fresh()->url);
        $this->put($url . '/' . $c->id, ['key' => ''] + $body + ['url' => 'https://erp.example.com'])->assertSessionHas('ok')->assertSessionMissing('warn');
        $this->get($url)->assertOk()->assertDontSee('مكشوفَين');

        // والافتراضيُّ القائمُ مثلُه: يُحذَّر منه، ويُحفظ من بابيه ما دام رابطُه هو هو
        foreach (['odoo.url' => $clear, 'odoo.db' => 'd', 'odoo.user' => 'ro@x.com', 'odoo.key' => 'k-1'] as $k => $v) $this->hubSetting($k, $v);
        $this->get($url)->assertOk()->assertSee('مكشوفَين');
        $this->post(route('integrations.odoo.defaults'), $body + ['url' => $clear])->assertSessionHas('ok')->assertSessionHas('warn', Odoo::KEY_IN_CLEAR);
        $this->post(route('settings.update'), ['odoo_url' => $clear, 'odoo_db' => 'd2', 'odoo_user' => 'ro@x.com', 'odoo_key' => 'k-2'])
            ->assertSessionHasNoErrors()->assertSessionHas('warn', Odoo::KEY_IN_CLEAR);
        $this->assertSame('d2', setting('odoo.db'));
    }

    public function test_التحذيرُ_للإنترنت_وحدَه(): void
    {
        foreach (['https://erp.example.com', 'http://10.0.0.5:8069', 'http://erp.local', 'http://odoo:8069', 'http://[fd00::1]/', '', null] as $u) {
            $this->assertNull(Odoo::clearKeyWarning($u), (string) $u);
        }
        foreach (['http://erp.example.com', 'HTTP://8.8.8.8:8069', 'http://[2606:4700:4700::1111]/'] as $u) {
            $this->assertSame(Odoo::KEY_IN_CLEAR, Odoo::clearKeyWarning($u), $u);
        }
    }
}
