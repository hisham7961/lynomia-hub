<?php

namespace Tests\Feature\Review25;

use App\Models\OdooConnection;
use App\Models\Setting;
use App\Support\Ops\Odoo;
use App\Support\Platform\Settings;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** استعادةُ النسخة: `BackupStopped` من القاعدة اللاحقة مع `ConnectionRestore`، ومفتاحُ الاتصال الافتراضي بعدها. */
class OdooRestoreStoppedTest extends TestCase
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
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/backups'));
        parent::tearDown();
    }

    /** @param array<string, string> $all */
    private function settings(array $all): void
    {
        DB::table('settings')->where('key', 'like', 'odoo.%')->delete();
        foreach ($all as $k => $v) Setting::query()->create(['key' => $k, 'value' => $v]);
        Cache::flush();
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);

        return (glob(storage_path('app/backups') . '/hub-*.json') ?: [''])[0];
    }

    private function restore(string $file): string
    {
        $code = Artisan::call('hub:import', ['file' => $file]);
        $said = Artisan::output();   // تُقرأ مرّةً واحدة
        $this->assertSame(0, $code, $said);

        return $said;
    }

    /** مسحُ مستورد الافتراضيّ لا يوقفه، والمسحُ يعلّم صفَّه القديم معطّلاً: فيحسبه الحارسُ «أُوقف بعد النسخة» */
    public function test_الافتراضيُّ_الذي_مُسح_مستوردُه_يعود_معطَّلاً_فلا_يُستورد_منه(): void
    {
        $this->openOdoo(DefaultConnection::adopt());
        $this->odooOrder('main.example.com', 1, '2026-03-01 10:00:00', '10.125');
        $file = $this->backup();
        $this->assertSame('done', ConnectionPurge::order(OdooConnection::adopted()));
        $this->assertTrue(OdooConnection::adopted()->active, 'لم يوقفه أحد');

        $said = $this->restore($file);
        $this->assertTrue(OdooConnection::adopted()->active, 'عاد معطَّلاً ولا زرَّ يفعّله، وقيل: ' . $said);
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->assertSame(1, DB::table('odoo_sales_orders')->count(), 'لم يُستورد شيء');
    }

    /** إفراغُ الإعدادات هو إيقافُ الافتراضيّ (§٥.٧)، وما أُوقف بعد النسخة يبقى موقوفاً ويُسمّى (§٥.٤) */
    public function test_الافتراضيُّ_الذي_أُوقف_بعد_النسخة_يبقى_متوقّفاً_ويُسمّى(): void
    {
        $this->openOdoo(DefaultConnection::adopt());
        $file = $this->backup();
        foreach (['odoo.key', 'odoo.url'] as $k) Settings::put($k, '', 'cli');
        $this->assertTrue(DefaultConnection::stopped(OdooConnection::adopted()));

        $said = $this->restore($file);
        $this->assertFalse(Odoo::configured());
        $this->assertStringContainsString('أُوقف هنا بعد هذه النسخة', $said);
        $this->assertTrue(OdooConnection::adopted()->active);
    }

    /** للمقارنة: خادمٌ آخر عُطّل بعد النسخة يبقى معطَّلاً ويُسمّى */
    public function test_خادمٌ_عُطّل_بعد_النسخة_يبقى_معطّلاً_ويُسمّى(): void
    {
        $c = $this->odooHost('b.example.com');
        $file = $this->backup();
        $c->forceFill(['active' => false])->save();
        $this->assertStringContainsString((string) $c->name, $this->restore($file));
        $this->assertFalse($c->fresh()->active);
        $this->assertFalse(MirrorSync::wanted($c->fresh()));
    }

    /** نسخةٌ أقدمُ من صفّ الافتراضيّ أُخذت وهو موقوفٌ ومفتاحُه محفوظ: `lastUrl()` تعود إلى صفِّ هذا الخادم لا خادمِ المفتاح */
    public function test_مفتاحٌ_عاد_من_نسخةٍ_بلا_رابط_يُقبل_لخادم_غيره(): void
    {
        $this->settings(['odoo.db' => 'old', 'odoo.user' => 'o@example.test', 'odoo.key' => 'KEY-OF-OLD']);
        $file = $this->backup();
        $this->settings(self::HERE);
        $this->assertNotNull(DefaultConnection::adopt());

        $this->assertStringContainsString('بلا رابطِ خادمه', $this->restore($file));
        $this->assertSame('', (string) setting('odoo.key', ''));
        try {
            Settings::put('odoo.url', self::HERE['odoo.url'], 'cli');
        } catch (\InvalidArgumentException) {
        }
        rescue(fn () => Odoo::for(null)->login(fresh: true), null, false);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'main.example.com') && str_contains($r->body(), 'KEY-OF-OLD'));
    }
}
