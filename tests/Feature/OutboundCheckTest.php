<?php

namespace Tests\Feature;

use App\Models\OdooConnection;
use App\Models\Webhook;
use App\Models\Website;
use App\Support\Platform\Settings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** `hub:outbound-check`: ما يرفضه الحارسُ من الاتصالات المحفوظة يُعرف باسمه قبل أن يُعرف بانقطاعه */
class OutboundCheckTest extends TestCase
{
    /** @return array{0: int, 1: string} */
    private function check(): array
    {
        return [Artisan::call('hub:outbound-check'), Artisan::output()];
    }

    public function test_يسمّي_المرفوضَ_ولا_يتصل_ولا_يطبع_سرّاً(): void
    {
        $this->seedCore();
        Http::fake();
        $this->app->instance('hub.dns', fn (string $h) => [str_contains($h, 'tail') ? '100.101.102.103' : '93.184.216.34']);
        OdooConnection::create(['name' => 'أودو المصنع', 'url' => 'https://odoo.tail.example', 'db' => 'd', 'username' => 'u', 'key_cipher' => 'KEY-QWXZ', 'active' => true]);
        OdooConnection::create(['name' => 'أودو موقوف', 'url' => 'https://off.tail.example', 'db' => 'd', 'username' => 'u', 'active' => false]);
        Webhook::create(['name' => 'ناقلُ المتجر', 'url' => 'https://hooks.example.com/services/TOKEN-QWXZ', 'secret' => 'S-QWXZ', 'events' => '*', 'active' => true]);
        Website::create(['name' => 'موقعُ المتجر', 'url' => 'https://site.example.com', 'monitor_url' => 'https://site.tail.example/health', 'monitor_on' => true]);
        Settings::put('ai.gateway_url', 'http://127.0.0.1:4000', 'test');
        $settings = \DB::table('settings')->count();

        [$code, $says] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('✗ أودو: أودو المصنع — odoo.tail.example', $says);
        $this->assertStringContainsString('100.101.102.103', $says);
        $this->assertStringContainsString('✗ مراقبة: موقعُ المتجر', $says);
        $this->assertStringContainsString('✓ ناقل: ناقلُ المتجر — hooks.example.com', $says);
        $this->assertStringContainsString('✓ بوّابة الذكاء — 127.0.0.1', $says);
        $this->assertStringContainsString('مرفوض: 2 من 4', $says);
        $this->assertStringNotContainsString('QWXZ', $says);
        $this->assertStringNotContainsString('موقوف', $says);
        $this->assertSame($settings, \DB::table('settings')->count());
        Http::assertNothingSent();

        Settings::put('monitor.allow_private', '1', 'test');
        [$code, $says] = $this->check();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('مفعَّل', $says);
    }

    public function test_بلا_اتصالٍ_محفوظ(): void
    {
        $this->seedCore();
        $this->assertSame([0, "لا اتصالَ محفوظاً.\n"], $this->check());
    }
}
