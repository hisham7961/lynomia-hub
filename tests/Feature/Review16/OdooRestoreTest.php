<?php

namespace Tests\Feature\Review16;

use App\Models\Company;
use App\Models\OdooConnection;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\PrivateRoute;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** مراجعةُ «اتصالات أودو»: النسخةُ الاحتياطية واستعادتُها بالأعمدة الجديدة. كلُّ اختبارٍ هنا عيبٌ يسقط به. */
class OdooRestoreTest extends TestCase
{
    use FakesOdooServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
        File::deleteDirectory(storage_path('app/backups'));
        foreach (['odoo.url' => 'https://main.example.com', 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => 'k'] as $k => $v) $this->hubSetting($k, $v);
        $this->odooHost('main.example.com')->forceDelete();   // يعرفه الخادمُ الوهميّ، ولا صفَّ له: الاتصالُ من الإعدادات
    }

    protected function tearDown(): void
    {
        File::deleteDirectory(storage_path('app/backups'));
        parent::tearDown();
    }

    private function backup(): string
    {
        $this->artisan('hub:backup')->assertExitCode(0);

        return (glob(storage_path('app/backups') . '/hub-*.json') ?: [''])[0];
    }

    /** يستعيد، ويقول ما أسقط الاستعادةَ بدل أن يُسقط الاختبارَ باستثناء */
    private function restore(string $file): ?string
    {
        try {
            $this->artisan('hub:import', ['file' => $file])->run();
        } catch (\Throwable $e) {
            return mb_substr($e->getMessage(), 0, 160);
        }

        return null;
    }

    public function test_نسخةٌ_أُخذت_قبل_مسح_مستورد_الاتصال_الافتراضي_لا_تُستعاد_أبداً(): void
    {
        $hub = $this->openOdoo(DefaultConnection::adopt());
        $file = $this->backup();
        $this->assertSame('done', ConnectionPurge::order(OdooConnection::adopted()));
        Company::query()->whereKey($hub->id)->update(['name_ar' => 'تبدّل بعد النسخة']);

        $this->assertNull($this->restore($file), 'سقطت استعادةُ المنشأة كلِّها بسبب صفّ الاتصال الافتراضي');
        $this->assertNotSame('تبدّل بعد النسخة', Company::query()->findOrFail($hub->id)->name_ar);
        $this->assertCount(1, MirrorScope::linkedIds($hub->id), 'لم يعد ربطُ الشركة بمصدرها');
    }

    public function test_نسخةٌ_تُستعاد_على_خادمٍ_تبنّى_اتصالَه_الافتراضي_تفقد_ربطَ_الشركات(): void
    {
        $hub = $this->openOdoo(DefaultConnection::adopt());
        $file = $this->backup();
        // خادمٌ آخر على الإعدادات نفسِها: تبنّت مهمّتُه اليوميّة الاتصالَ بصفٍّ غيرِ صفّ النسخة
        DB::table('odoo_companies')->delete();
        DB::table('odoo_connections')->delete();
        $this->assertNotNull(DefaultConnection::adopt());

        $this->assertNull($this->restore($file), 'سقطت استعادةُ المنشأة كلِّها بسبب صفّ الاتصال الافتراضي');
        $this->assertCount(1, MirrorScope::linkedIds($hub->id), 'رُبطت الشركةُ باتصالٍ لا وجودَ له');
    }

    /** السببُ نفسُه في `odoo_private_routes.connection_id`. يسقط على SQLite وحدَها: MySQL يكتب فوق الصفّ الأحدث */
    public function test_نسخةٌ_فيها_إذنُ_وجهةٍ_أُعيد_طلبُه_بعدها_لا_تُستعاد(): void
    {
        $this->app->instance('hub.dns', fn (string $h) => ['10.20.30.40']);
        PrivateRoute::ask('default', 'https://main.example.com');
        $file = $this->backup();
        PrivateRoute::ask('default', 'https://main.example.com');

        $this->assertNull($this->restore($file), 'سقطت استعادةُ المنشأة كلِّها بسبب إذن وجهةٍ أُعيد طلبُه');
    }

    /** قبل الفرع كان الرابطُ يعود من النسخة كما هو. والقائمُ بـhttp وعد التقريرُ أن يبقى يعمل، ولا تُقبل كتابتُه من جديد */
    #[DataProvider('kept')]
    public function test_استعادةُ_النسخة_تُسقط_رابطَ_أودو_الافتراضي(string $url, array $dns): void
    {
        DB::table('settings')->where('key', 'odoo.url')->update(['value' => json_encode($url)]);   // قائمٌ من قبل هذه النسخة
        Cache::flush();
        $file = $this->backup();
        DB::table('settings')->where('key', 'like', 'odoo.%')->delete();   // خادمٌ جديد
        Cache::flush();
        $this->app->instance('hub.dns', fn (string $h) => $dns);
        $this->assertNull($this->restore($file));
        $this->assertSame($url, (string) setting('odoo.url', ''));
    }

    public static function kept(): array
    {
        return ['والاسمُ لا يُحلّ بعد' => ['https://main.example.com', []], 'وهو http قائم' => ['http://main.example.com', ['93.184.216.34']]];
    }
}
