<?php

namespace Tests\Feature\Review16;

use App\Models\OdooConnection;
use App\Support\Sources\Odoo\OdooAddress;
use App\Support\Sources\Odoo\PrivateRoute;
use Tests\TestCase;

/** مراجعةُ «اتصالات أودو»: الوجهةُ والإذنُ الخاصّ. كلُّ اختبارٍ هنا عيبٌ يسقط به. */
class OdooDestinationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->app->instance('hub.own_addresses', []);
    }

    private function connection(string $url): OdooConnection
    {
        return OdooConnection::create(['name' => 'أودو', 'url' => $url, 'db' => 'd', 'username' => 'r@example.test', 'key_cipher' => 'k', 'active' => true]);
    }

    /** الرفضُ نفسُه الذي يُقال لكلِّ رابطٍ آخر: «احذفهما منه، فالرابطُ يظهر في الشاشات والسجلّ» */
    public function test_كلمةُ_مرورٍ_في_الرابط_تُقبل_متى_كان_للاتصال_طلبُ_وجهةٍ_خاصة(): void
    {
        $this->app->instance('hub.dns', fn (string $h) => ['10.0.0.5']);
        $c = $this->connection('https://erp.company.example');
        PrivateRoute::ask($c->id, $c->url);

        $this->actingAs($this->owner)->put(route('integrations.odoo.update', $c->id), ['name' => 'أودو', 'url' => 'https://admin:pw-771903@erp.company.example', 'db' => 'd', 'username' => 'r@example.test']);
        $this->assertSame('https://erp.company.example', $c->fresh()->url);
    }

    /** «لا يفتحه إذنٌ ولا مفتاحُ إعداد» (`OdooAddress::CLOUD`). والمُحلِّلُ يسأل عن IPv4 وحدَه، وcurl يصل IPv6 */
    public function test_مع_السماح_بالداخليّ_يُنادى_اسمٌ_لم_يُعرف_عنوانُه_فلا_يُفحص_أهو_للسحابة(): void
    {
        $this->hubSetting('monitor.allow_private', '1');
        $this->app->instance('hub.dns', fn (string $h) => []);
        $this->assertFalse(OdooAddress::way('default', 'https://only-v6.example.com')['ok']);
    }
}
