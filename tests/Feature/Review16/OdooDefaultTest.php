<?php

namespace Tests\Feature\Review16;

use App\Models\Mirror\OdooSalesOrder;
use App\Models\OdooConnection;
use App\Support\Platform\Settings;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\KeyLife;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** مراجعةُ «اتصالات أودو»: الاتصالُ الافتراضي. كلُّ اختبارٍ هنا عيبٌ يسقط به. */
class OdooDefaultTest extends TestCase
{
    use FakesOdooServer;

    private const FORM = ['url' => 'https://main.example.com', 'db' => 'd', 'username' => 'r@example.test', 'key' => 'k'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
        $this->odooHost('main.example.com')->forceDelete();
        foreach (['odoo.url' => self::FORM['url'], 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => 'k'] as $k => $v) $this->hubSetting($k, $v);
    }

    /** «استعِد الافتراضي» لمجموعة المالية والتكامل (أو `hub:set odoo.url ""`)، ثم كُتب الاتصالُ نفسُه من جديد */
    public function test_تفريغُ_إعدادات_الافتراضي_ثم_إعادتُها_نفسِها_تُخرج_أرقامَه_وتمحو_ربطَ_شركاته(): void
    {
        $c = DefaultConnection::adopt();
        $hub = $this->openOdoo($c);
        $this->odooOrder('main.example.com', 1, '2026-03-01 10:00:00', '10');
        $this->assertSame('done', MirrorSync::run($c->fresh(), 20)['status']);
        $live = fn () => [count(MirrorScope::linkedIds($hub->id)), OdooSalesOrder::query()->whereNull('removed_at')->count()];
        $this->assertSame([1, 1], $live());

        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])
            ->post(route('settings.restore'), ['group' => '💼 المالية والدعم والتكامل'])->assertSessionHasNoErrors();
        $this->assertSame('', (string) setting('odoo.url', ''));
        $this->assertSame([1, 1], $live(), 'التفريغُ وحدَه لا يُخرج شيئاً');

        $this->post(route('integrations.odoo.defaults'), self::FORM)->assertSessionHasNoErrors();
        $this->assertSame([1, 1], $live(), 'الخادمُ والقاعدةُ والمستخدمُ أنفسُهم، وخرجت أرقامُهم ومُحي ربطُ الشركات');
    }

    /** «ويبقى مفتوحاً حتى يتبدّل المفتاحُ أو تاريخُه» (تقريرُ الدفعة). ومن شاشة الإعدادات لا حقلَ للتاريخ أصلاً */
    public function test_مفتاحٌ_بُدّل_من_الإعدادات_يبقى_التنبيهُ_بانتهاء_القديم(): void
    {
        DefaultConnection::adopt()->forceFill(['key_ends_on' => now()->addDays(5)->toDateString()])->save();
        $this->assertSame(1, KeyLife::remind());
        $stored = fn () => DB::table('settings')->where('key', 'odoo.key')->value('value');
        $was = $stored();
        $this->actingAs($this->owner)->post(route('settings.update'), ['odoo_key' => 'k-new-882143'])->assertSessionHasNoErrors();
        $this->assertNotSame($was, $stored(), 'بُدّل المفتاح');
        $this->assertSame(0, KeyLife::remind(), 'يقال للمالكين إن مفتاحاً لم يعد مستعملاً ينتهي');
    }
}
