<?php

namespace Tests\Feature\Review25;

use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use App\Support\Platform\Settings;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\OdooAddress;
use App\Support\Sources\Odoo\PrivateRoute;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** ضمُّ `hub:outbound-check` (v2.635.5) مع إذن الوجهة الخاصة: الأمرُ يسأل الحارسَ العامّ لا حارسَ عميل أودو. */
class OdooOutboundCheckTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        Http::fake();
    }

    private function dns(string $ip): void
    {
        $this->app->instance('hub.dns', fn (string $h) => [$ip]);
    }

    private function server(string $url): OdooConnection
    {
        return OdooConnection::query()->create(['name' => 'أودو المصنع', 'url' => $url, 'db' => 'd', 'username' => 'u', 'key_cipher' => 'k', 'active' => true]);
    }

    public function test_وجهةٌ_أذن_بها_المالك_يقول_الأمرُ_إنها_مرفوضة(): void
    {
        $this->dns('100.101.102.103');
        $c = $this->server('https://odoo.tail.example');
        $route = PrivateRoute::ask($c->id, $c->url);
        $this->assertNull(PrivateRoute::allow($route, PrivateRoute::seen($route), 'خادمُنا', null, $this->owner));
        $this->assertTrue(OdooAddress::way($c->id, $c->url)['ok'], 'العميلُ يبلغه');

        $code = Artisan::call('hub:outbound-check');
        $this->assertStringContainsString('✓ أودو: أودو المصنع', Artisan::output());
        $this->assertSame(0, $code);
    }

    public function test_عنوانُ_السحابة_مع_المفتاح_العام_يقول_الأمرُ_إنه_مسموح(): void
    {
        $this->dns('169.254.169.254');
        $c = $this->server('https://meta.example.com');
        Settings::put('monitor.allow_private', '1', 'test');
        $this->assertFalse(OdooAddress::way($c->id, $c->url)['ok'], 'العميلُ يرفضه');

        $this->assertSame(1, Artisan::call('hub:outbound-check'), Artisan::output());
    }

    public function test_الاتصالُ_الافتراضي_يُعدّ_مرّتين(): void
    {
        $this->dns('93.184.216.34');
        foreach (['odoo.url' => 'https://main.example.com', 'odoo.db' => 'd', 'odoo.user' => 'u', 'odoo.key' => 'k'] as $k => $v) $this->hubSetting($k, $v);
        $this->assertNotNull(DefaultConnection::adopt());
        $this->assertTrue(Odoo::configured());
        Artisan::call('hub:outbound-check');
        $this->assertSame(1, substr_count(Artisan::output(), 'main.example.com'));
    }
}
