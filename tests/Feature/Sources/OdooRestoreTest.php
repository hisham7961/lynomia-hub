<?php

namespace Tests\Feature\Sources;

use App\Models\Setting;
use App\Support\Ops\Odoo;
use App\Support\Platform\Settings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/**
 * اتصالاتُ أودو في النسخة الاحتياطية وملفّ الإعدادات: ما يعود يعود لخادمٍ واحد، ولا يبقى شيءٌ معلَّقاً بما لا وجودَ له.
 */
class OdooRestoreTest extends TestCase
{
    use FakesOdooServer;

    private const HERE = ['odoo.url' => 'https://main.example.com', 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
        File::deleteDirectory(storage_path('app/backups'));
        $this->odooHost('main.example.com')->forceDelete();
        $this->settings(self::HERE);
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/backups'));
        parent::tearDown();
    }

    /** ما في الإعدادات من `odoo.*` هو هذا وحدَه، كما كُتب من قبل بلا حُكمٍ عليه @param array<string, string> $all */
    private function settings(array $all): void
    {
        DB::table('settings')->where('key', 'like', 'odoo.%')->delete();
        foreach ($all as $k => $v) Setting::query()->create(['key' => $k, 'value' => $v]);
        Cache::flush();
    }

    /** @return array<string, string> ما يقرؤه العميلُ الآن */
    private function now(): array
    {
        $o = Odoo::for(null);

        return ['odoo.url' => $o->host(), 'odoo.db' => $o->database(), 'odoo.user' => $o->account(), 'odoo.key' => (string) setting('odoo.key', '')];
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);

        return (glob(storage_path('app/backups') . '/hub-*.json') ?: [''])[0];
    }

    /* ───────────── ملفُّ الإعدادات ───────────── */

    /** @param array<string, string> $settings @return array<string, string> ما رُدّ، بسببه */
    private function read(array $settings): array
    {
        $this->post(route('settings.import'), ['file' => UploadedFile::fake()->createWithContent('s.json', json_encode(['settings' => $settings]))])->assertRedirect();

        return array_column(session('hub.settings.import')['bad'], 'why', 'key');
    }

    /** رابطٌ رُدّ وقاعدةٌ كُتبت يصيران خادمَ اليوم بقاعدةِ خادمٍ آخر: تُكتب معاً أو لا يُكتب منها شيء، ويُقال السبب */
    public function test_ملفُّ_الإعدادات_يكتب_بياناتِ_أودو_معاً_أو_لا_يكتب_منها_شيئاً(): void
    {
        $other = ['odoo.url' => 'https://main.example.com', 'odoo.db' => 'db2', 'odoo.user' => 'r2@example.test'];
        foreach ([
            'رابطٌ مرفوض' => [['odoo.url' => 'http://old.example.com'] + $other, 'ورُدّ منها odoo.url'],
            'بلا القاعدة' => [array_diff_key($other, ['odoo.db' => 1]), 'وليس في الملفّ odoo.db'],
            'القاعدةُ وحدَها' => [['odoo.db' => 'db2'], 'وليس في الملفّ odoo.url، odoo.user'],
            'ومعها مفتاحٌ لا يُستورد' => [$other + ['odoo.key' => 'k2'], 'ورُدّ منها odoo.key'],
        ] as $name => [$file, $why]) {
            $bad = $this->read($file + ['app.name' => $name]);
            $this->assertEqualsCanonicalizing(array_keys(array_diff_assoc($file, self::HERE)), array_keys($bad), $name);
            $this->assertStringContainsString('تُكتب معاً أو لا يُكتب منها شيء، ' . $why, implode(' | ', $bad), $name);
            $this->get(route('settings.edit'))->assertOk()->assertSee('تُكتب معاً أو لا يُكتب منها شيء');
            $this->post(route('settings.import.apply'))->assertSessionHas('ok');
            $this->assertSame([self::HERE, $name], [$this->now(), setting('app.name')], $name);
        }

        // وكاملةً تُكتب. وعلى خادمٍ بلا اتصالٍ لا شيءَ تختلط به
        $this->assertSame([], $this->read($other));
        $this->post(route('settings.import.apply'))->assertSessionHas('ok');
        $this->assertSame($other + self::HERE, $this->now());
        $this->settings([]);
        $this->assertSame([], $this->read(['odoo.db' => 'db3']));
        $this->post(route('settings.import.apply'))->assertSessionHas('ok');
        $this->assertSame('db3', $this->now()['odoo.db']);
    }

    /** بين قراءة الملفّ وتأكيده تبدّل الخادمُ هنا، أو تبدّل جوابُ DNS ساعةَ الكتابة: لا يُكتب شيءٌ منها، ويُكتب ما سواها */
    public function test_ما_تبدّل_بين_قراءة_الملف_وتطبيقه_لا_يخلط_خادمين(): void
    {
        $file = ['odoo.url' => 'https://main.example.com', 'odoo.db' => 'db2', 'odoo.user' => 'r@example.test'];
        $this->assertSame([], $this->read($file + ['app.name' => 'منشأة ١']));
        $this->settings($there = ['odoo.url' => 'https://b.example.com', 'odoo.db' => 'b', 'odoo.user' => 'b@example.test', 'odoo.key' => 'kb']);
        $this->app->instance('hub.dns', fn (string $h) => $h === 'main.example.com' ? [] : ['93.184.216.34']);
        $this->post(route('settings.import.apply'))->assertSessionHas('warn', fn (string $v) => str_contains($v, 'odoo.db — ') && str_contains($v, 'تعذّر تحليل'));
        $this->assertSame([$there, 'منشأة ١'], [$this->now(), setting('app.name')]);

        // حُكم عليه فقُبل، ثم رُدّ وهو يُكتب
        $this->settings([]);
        [$asked, $most] = [0, PHP_INT_MAX];
        $this->app->instance('hub.dns', function () use (&$asked, &$most) { return ++$asked > $most ? [] : ['93.184.216.34']; });
        $this->assertSame([], $this->read($file + ['app.name' => 'منشأة ٢']));
        $most = 2 * $asked;
        $this->post(route('settings.import.apply'))->assertSessionHas('warn', fn (string $v) => str_contains($v, 'odoo.user — رُدّ رابطُ أودو'));
        $this->assertSame([['', '', '', ''], 'منشأة ٢'], [array_values($this->now()), setting('app.name')]);
    }

    /* ───────────── النسخةُ وإعداداتُها ───────────── */

    /** نسخةٌ من خادمٍ لا مفتاحَ فيه: رابطُها لا يُكمَل بمفتاح هذا الخادم، فلا يُرسل إليه */
    public function test_نسخةٌ_غاب_عنها_بعضُ_بيانات_أودو_لا_تُكمَل_ببيانات_خادمٍ_آخر(): void
    {
        $this->settings($old = ['odoo.url' => 'https://old.example.com', 'odoo.db' => 'old', 'odoo.user' => 'old@example.test']);
        $file = $this->backup();
        $this->settings(self::HERE);
        $this->artisan('hub:import', ['file' => $file])->assertSuccessful();
        $this->assertSame($old + ['odoo.key' => ''], $this->now());
        $this->assertFalse(Odoo::configured());

        // ونسخةٌ لا تذكر أودو أصلاً لا تمسّ ما هنا
        $this->settings([]);
        File::deleteDirectory(storage_path('app/backups'));
        $file = $this->backup();
        $this->settings(self::HERE);
        $this->artisan('hub:import', ['file' => $file])->assertSuccessful();
        $this->assertSame(self::HERE, $this->now());
    }

    /** وما خالف منها صيغةَ الكتالوج يُسقط أربعتَها ويُقال، ويُستعاد ما سواها */
    public function test_قيمةٌ_مردودةٌ_من_بيانات_أودو_في_النسخة_تردّها_كلَّها(): void
    {
        $this->settings(['odoo.url' => 'https://old.example.com', 'odoo.db' => 'old db', 'odoo.user' => 'old@example.test', 'odoo.key' => 'old']);
        $this->hubSetting('app.name', 'من النسخة');
        $file = $this->backup();
        $this->settings(self::HERE);
        $this->hubSetting('app.name', 'بعد النسخة');
        $groups = Settings::catalog();
        foreach ($groups as $g => $items) if (isset($items['odoo.db'])) $groups[$g]['odoo.db']['validation'] = ['re' => '/^\S+$/D', 'msg' => 'بلا مسافات'];
        config(['hub_settings.groups' => $groups]);
        $this->artisan('hub:import', ['file' => $file])->expectsOutputToContain('لم يُكتب شيءٌ من بيانات الاتصال الافتراضي بأودو: اسم قاعدة بيانات أودو — بلا مسافات')->assertSuccessful();
        $this->assertSame([self::HERE, 'من النسخة'], [$this->now(), setting('app.name')]);
    }
}
