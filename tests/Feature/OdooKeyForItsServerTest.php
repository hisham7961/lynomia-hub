<?php

namespace Tests\Feature;

use App\Console\Commands\HubDemo;
use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use App\Support\Platform\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * **مفتاحُ أودو لخادمه وحدَه.** كان يكفي تبديلُ الرابط وتركُ المفتاح فارغاً ثم ضغطةُ «اختبر» ليصل المفتاحُ المحفوظ إلى أيِّ
 * خادمٍ كُتب، بحساب المالك أو بجلسةٍ سُرقت منه. والآن لا يُحفظ خادمٌ آخر إلا ومفتاحُه مكتوبٌ معه، من أيِّ باب.
 */
class OdooKeyForItsServerTest extends TestCase
{
    private const HOME = 'https://a.example.com';

    private const KEY = 'home-key-440917';

    private const NEW_KEY = 'other-key-551028';

    /** أيُّ فرقٍ في المضيف أو المنفذ أو المسار خادمٌ آخر */
    private const OTHERS = ['https://elsewhere.example.net', 'https://a.example.com.elsewhere.example.net', 'https://a.example.com:8443', 'https://a.example.com/second'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        Http::fake(fn ($q) => Http::response(['jsonrpc' => '2.0', 'result' => str_contains($q->body(), 'version') ? ['server_version' => '17.0'] : 7]));
        $this->actingAs($this->owner);
    }

    private function row(string $url = self::HOME, ?string $key = self::KEY): OdooConnection
    {
        return OdooConnection::query()->create(['name' => 'أودو المتجر', 'url' => $url, 'db' => 'd', 'username' => 'r@example.test', 'key_cipher' => $key, 'active' => true]);
    }

    private function settings(): void
    {
        foreach (['odoo.url' => self::HOME, 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => self::KEY] as $k => $v) $this->hubSetting($k, $v);
    }

    /** @return array<string, string> */
    private function form(string $url, string $key = ''): array
    {
        return ['name' => 'اسمٌ جديد', 'url' => $url, 'db' => 'd', 'username' => 'r@example.test', 'key' => $key];
    }

    /** @return list<string> المفاتيحُ التي وصلت هذا المضيف */
    private function reached(string $host): array
    {
        return array_values(array_filter([self::KEY, self::NEW_KEY], fn (string $key) => Http::recorded(
            fn ($q) => parse_url($q->url(), PHP_URL_HOST) === $host && str_contains($q->body() . json_encode($q->headers()), $key))->isNotEmpty()));
    }

    public function test_خادمٌ_بُدّل_بلا_مفتاحه_لا_يُحفظ_منه_شيءٌ_ولا_يصله_المحفوظ(): void
    {
        $c = $this->row();
        foreach (self::OTHERS as $url) {
            $this->put(route('integrations.odoo.update', $c->id), $this->form($url))->assertSessionHasErrors(['key' => Odoo::KEY_OF_ANOTHER]);
            $this->assertSame(['أودو المتجر', self::HOME, self::KEY], [$c->fresh()->name, $c->fresh()->url, $c->fresh()->key_cipher], $url);
        }
        $this->post(route('integrations.odoo.test', $c->id));
        $this->assertSame([[self::KEY], []], [$this->reached('a.example.com'), $this->reached('elsewhere.example.net')]);

        // وبمفتاحه يُحفظ، ولا يصله إلا هو
        $this->put(route('integrations.odoo.update', $c->id), $this->form(self::OTHERS[0], self::NEW_KEY))->assertSessionHasNoErrors();
        $this->post(route('integrations.odoo.test', $c->id));
        $this->assertSame([self::NEW_KEY], $this->reached('elsewhere.example.net'));
    }

    /** الخادمُ نفسُه بكتابةٍ أخرى، ومن http إلى https عليه، وما لا مفتاحَ له: لا يُطلب مفتاح */
    public function test_ما_ليس_خادماً_آخر_لا_يُطلب_له_مفتاح(): void
    {
        $c = $this->row();
        foreach ([self::HOME, self::HOME . '/', 'https://A.example.com:443'] as $url) {
            $this->put(route('integrations.odoo.update', $c->id), $this->form($url))->assertSessionHasNoErrors();
            $this->assertSame([$url, self::KEY], [$c->fresh()->url, $c->fresh()->key_cipher]);
        }
        foreach (['http://a.example.com', 'http://a.example.com:8069'] as $clear) {
            $plain = $this->row($clear);
            $this->put(route('integrations.odoo.update', $plain->id), $this->form(self::HOME . ':8443'))->assertSessionHasErrors('key');
            $this->put(route('integrations.odoo.update', $plain->id), $this->form(self::HOME))->assertSessionHasNoErrors();
            $this->assertSame([self::HOME, self::KEY], [$plain->fresh()->url, $plain->fresh()->key_cipher]);
        }

        $empty = $this->row(key: null);
        $this->put(route('integrations.odoo.update', $empty->id), $this->form(self::OTHERS[0]))->assertSessionHasNoErrors();
        $this->assertSame(self::OTHERS[0], $empty->fresh()->url);
    }

    /** ولاتصال الإعدادات: من مركز التكاملات ومن شاشة الإعدادات ومن معاينتها */
    public function test_الاتصالُ_الافتراضي_كذلك_من_شاشتيه(): void
    {
        $this->settings();
        $screen = fn (string $url, array $more = []) => ['odoo_url' => $url, 'odoo_db' => 'd2', 'odoo_user' => 'r@example.test'] + $more;
        foreach (self::OTHERS as $url) {
            $this->post(route('integrations.odoo.defaults'), $this->form($url))->assertSessionHasErrors(['key' => Odoo::KEY_OF_ANOTHER]);
            foreach (['settings.update', 'settings.preview'] as $name) {
                $this->post(route($name), $screen($url) + ['app_name' => 'اسمٌ جديد'])->assertSessionHasErrors('odoo')
                    ->assertSessionHas('warn', fn (string $v) => str_contains($v, Odoo::KEY_OF_ANOTHER));
            }
            $this->assertSame([self::HOME, 'd', self::KEY], [setting('odoo.url'), setting('odoo.db'), setting('odoo.key')], $url);
        }
        $this->assertNotSame('اسمٌ جديد', setting('app.name'));
        $this->post(route('settings.odoo.test'));
        $this->assertSame([[self::KEY], []], [$this->reached('a.example.com'), $this->reached('elsewhere.example.net')]);

        // حفظُ ما سواه لا يُطلب له مفتاح
        $this->post(route('settings.update'), $screen(self::HOME . '/'))->assertSessionHasNoErrors();
        $this->assertSame(['d2', self::KEY], [setting('odoo.db'), setting('odoo.key')]);

        // وبمفتاحه يُحفظ من البابين
        $this->post(route('settings.update'), $screen(self::OTHERS[0], ['odoo_key' => self::NEW_KEY]))->assertSessionHasNoErrors();
        $this->assertSame([self::OTHERS[0], self::NEW_KEY], [setting('odoo.url'), setting('odoo.key')]);
        $this->post(route('settings.odoo.test'));
        $this->assertSame([self::NEW_KEY], $this->reached('elsewhere.example.net'));
        $this->post(route('integrations.odoo.defaults'), $this->form(self::HOME, self::KEY))->assertSessionHasNoErrors();
        $this->assertSame([self::HOME, self::KEY], [setting('odoo.url'), setting('odoo.key')]);
    }

    /** ملفُّ الإعدادات لا يحمل سرّاً: خادمٌ آخر فيه لا يُكتب حيث مفتاحٌ محفوظ، ويُكتب حيث لا مفتاح */
    public function test_ملفُّ_الإعدادات_لا_يبدّل_خادمَ_مفتاحٍ_محفوظ(): void
    {
        $this->settings();
        $file = fn () => UploadedFile::fake()->createWithContent('s.json', (string) json_encode(['settings' => ['odoo.url' => self::OTHERS[0], 'odoo.db' => 'd2', 'odoo.user' => 'r@example.test']]));
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('settings.import'), ['file' => $file()]);
        $this->get(route('settings.edit'))->assertOk()->assertSee(Odoo::KEY_OF_ANOTHER);
        $this->post(route('settings.import.apply'));
        $this->assertSame([self::HOME, self::KEY], [setting('odoo.url'), setting('odoo.key')]);

        Settings::put('odoo.key', '', 'cli');
        $this->post(route('settings.import'), ['file' => $file()]);
        $this->post(route('settings.import.apply'));
        $this->assertSame([self::OTHERS[0], ''], [setting('odoo.url'), (string) setting('odoo.key')]);
    }

    /** الأمرُ يكتب قيمةً واحدة: يقول كيف يُبدَّل الخادمُ منه، والطريقُ الذي يقوله يعمل */
    public function test_الطرفيّة_تردّه_وتقول_كيف(): void
    {
        $this->settings();
        $this->artisan('hub:set', ['key' => 'odoo.url', 'value' => self::OTHERS[0]])->expectsOutputToContain('فرّغ odoo.key')->assertFailed();
        $this->assertSame(self::HOME, setting('odoo.url'));
        foreach (['odoo.key' => '', 'odoo.url' => self::OTHERS[0], 'odoo.db' => 'd2'] as $k => $v) $this->artisan('hub:set', ['key' => $k, 'value' => $v])->assertSuccessful();
        $this->artisan('hub:set', ['key' => 'odoo.key', 'value' => self::NEW_KEY])->assertSuccessful();
        $this->assertSame([self::OTHERS[0], self::NEW_KEY], [setting('odoo.url'), setting('odoo.key')]);
        // ورفضٌ لسببٍ آخر لا يُدلّ على ما لا ينفعه
        $this->artisan('hub:set', ['key' => 'odoo.url', 'value' => self::HOME])->expectsOutputToContain(Odoo::KEY_OF_ANOTHER)->assertFailed();
    }

    /** بياناتُ التجربة تملأ الفارغ من الإعدادات: رابطٌ فُرّغ وبقي مفتاحُه لا يُملأ بخادم التجربة */
    public function test_خادمُ_التجربة_لا_يُكتب_لمفتاحٍ_محفوظ(): void
    {
        $this->settings();
        $this->artisan('hub:set', ['key' => 'odoo.url', 'value' => ''])->assertSuccessful();
        $seed = fn () => (fn () => $this->seedSettings())->call(new HubDemo());
        $seed();
        $this->assertSame(['', self::KEY], [(string) setting('odoo.url'), setting('odoo.key')]);
        $this->artisan('hub:set', ['key' => 'odoo.key', 'value' => ''])->assertSuccessful();
        $seed();
        $this->assertSame('https://demo-company.odoo.com', setting('odoo.url'));
    }
}
