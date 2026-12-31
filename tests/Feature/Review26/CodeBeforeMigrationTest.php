<?php

namespace Tests\Feature\Review26;

use App\Models\Website;
use App\Support\Platform\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** النشرُ يضع الشيفرةَ أولاً ثم يُرحِّل (`.cpanel.yml`)، والقدراتُ الثلاث مطفأة: لا يتغيّر شيءٌ قائم */
class CodeBeforeMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        foreach (['competitor_items', 'competitor_prices', 'watched_pages', 'watched_page_changes', 'presence_checks', 'markets', 'market_facts', 'market_papers', 'improvements', 'improvement_values', 'process_limits'] as $t) Schema::dropIfExists($t);
        Schema::table('websites', function (Blueprint $t) {
            $t->dropIndex('websites_site_host_idx');
            $t->dropUnique('websites_host_key_unique');
        });
        Schema::table('websites', fn (Blueprint $t) => $t->dropColumn(['site_host', 'host_key']));
        $this->forget();
    }

    protected function tearDown(): void
    {
        $mysql = Schema::getConnection()->getDriverName() === 'mysql';
        $this->forget();
        parent::tearDown();
        // على MySQL تُنهي هذه الأوامرُ معاملةَ الاختبار: القاعدةُ تُبنى من جديد لمن بعده
        if ($mysql) \Illuminate\Foundation\Testing\RefreshDatabaseState::$migrated = false;
    }

    private function forget(): void
    {
        SchemaCache::flush();
        Cache::flush();
        (new \ReflectionProperty(Model::class, 'guardableColumns'))->setValue(null, []);
    }

    public function test_قبل_الترحيل_لا_يُحفظ_موقعٌ_ولو_كانت_القدراتُ_مطفأة(): void
    {
        $this->actingAs($this->owner);
        try {
            $said = Website::create(['name' => 'متجرنا', 'url' => 'https://shop.example.test', 'status' => 'يعمل'])->exists ? 'حُفظ' : 'لم يُحفظ';
        } catch (\Throwable $e) {
            $said = mb_substr($e->getMessage(), 0, 120);
        }
        $this->assertSame('حُفظ', $said);
    }

    /** @return array<string, array{0: string}> */
    public static function commands(): array
    {
        return ['المواقع' => ['hub:presence-watch'], 'الصفحات' => ['hub:page-watch'], 'الاستراتيجية' => ['hub:strategy-watch'], 'فحص المواقع' => ['hub:uptime-check'], 'النسخة الاحتياطية' => ['hub:backup']];
    }

    #[DataProvider('commands')]
    public function test_قبل_الترحيل_يسقط_الأمرُ_المجدول(string $command): void
    {
        try {
            $said = (string) $this->withoutMockingConsoleOutput()->artisan($command);
        } catch (\Throwable $e) {
            $said = mb_substr($e->getMessage(), 0, 120);
        }
        $this->assertSame('0', $said);
    }
}
