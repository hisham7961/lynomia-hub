<?php

namespace Tests\Feature\Sources;

use App\Models\Mirror\OdooCompany;
use App\Models\Mirror\OdooSalesOrder;
use App\Models\OdooConnection;
use App\Support\Ops\Odoo;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\Odoo\ConnectionPurge;
use App\Support\Sources\Odoo\DefaultConnection;
use App\Support\Sources\Odoo\KeyLife;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\PrivateRoute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** تفاصيلُ الاتصال تُضاف ولا تكلّف المالكَ شيئاً: القائمُ يعمل بعد الهجرة بلا إعادة إدخال، والشيفرةُ تعمل قبلها. */
class OdooUpgradeTest extends TestCase
{
    use FakesOdooServer;

    private object $details;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->bootOdooServer();
        $this->details = require database_path('migrations/2027_01_04_000101_add_details_to_odoo_connections.php');
    }

    protected function tearDown(): void
    {
        $this->forgetColumns();
        parent::tearDown();
    }

    /** عمليّةٌ جديدة: خرائطُ الأعمدة ساكنةٌ في العمليّة، ومنها خريطةُ حراسة التعبئة في Eloquent */
    private function forgetColumns(): void
    {
        SchemaCache::flush();
        Cache::flush();
        (new \ReflectionProperty(Model::class, 'guardableColumns'))->setValue(null, []);
    }

    /** القاعدةُ كما كانت قبل هذه النسخة */
    private function before(): void
    {
        $this->details->down();
        $this->forgetColumns();
        $this->assertFalse(Schema::hasColumn('odoo_connections', 'protocol'));
        $this->assertFalse(Schema::hasTable('odoo_private_routes'));
    }

    private function after(): void
    {
        $this->details->up();
        $this->forgetColumns();
    }

    private function settings(string $host = 'main.example.com'): void
    {
        foreach (['odoo.url' => 'https://' . $host, 'odoo.db' => 'd', 'odoo.user' => 'r@example.test', 'odoo.key' => 'k'] as $k => $v) $this->hubSetting($k, $v);
    }

    public function test_الاتصالات_القائمة_تعمل_بعد_الهجرة_بلا_إعادة_إدخال(): void
    {
        $this->before();
        $this->settings();
        $c = $this->odooHost('a.example.com');
        $off = OdooConnection::query()->create(['name' => 'معطّل', 'url' => 'https://off.example.com', 'db' => 'd', 'username' => 'r@example.test', 'key_cipher' => 'k2', 'active' => false, 'notes' => 'ملاحظة']);
        $hub = $this->openOdoo($c);
        $this->odooOrder('a.example.com', 1, '2026-03-01 10:00:00', '10.125');
        $this->assertSame('done', MirrorSync::run($c->fresh(), 20)['status']);
        $was = DB::table('odoo_connections')->orderBy('id')->get()->keyBy('id');

        $this->after();

        // كلُّ قيمةٍ كما كانت، والمفتاحُ المشفَّرُ حرفاً بحرف، والجديدُ فارغ، ولا صفَّ زاد
        $now = DB::table('odoo_connections')->orderBy('id')->get()->keyBy('id');
        $this->assertCount(2, $now);
        foreach ($was as $id => $row) foreach ((array) $row as $column => $value) $this->assertSame($value, $now[$id]->{$column}, $column);
        foreach (['protocol', 'page_size', 'timeout_seconds', 'key_ends_on', 'health', 'failed_why', 'rights', 'adopted_from'] as $column) $this->assertNull($now[$c->id]->{$column}, $column);

        // ويعمل كما كان: الدخولُ والاستيرادُ والأرقامُ المستوردة، والمعطّلُ بقي معطّلاً
        $this->assertSame(7, Odoo::for($c->id)->login());
        $this->assertSame(Odoo::RPC, Odoo::for($c->id)->protocol());
        $this->odooOrder('a.example.com', 2, '2026-03-02 10:00:00', '5', [], gmdate('Y-m-d H:i:s'));
        $this->assertSame('done', MirrorSync::run($c->fresh(), 20)['status']);
        $this->assertSame(2, OdooSalesOrder::query()->count());
        $this->assertCount(1, MirrorScope::forCompany($hub->id));
        $this->assertStringContainsString('معطّل', (string) Odoo::for($off->id)->error());
        // والافتراضيُّ كما كان
        $this->assertSame(7, Odoo::for(null)->login());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/json/2/'));
        $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk()->assertSee('البروتوكول')->assertSee('ينتهي المفتاحُ في');
    }

    /** الشيفرةُ تصل الخادمَ قبل هجرتها: لا شاشةَ تسقط، ولا اتصالَ يقف، وما يلزمه عمودٌ جديدٌ يقول ذلك */
    public function test_الشيفرة_تعمل_قبل_الهجرة(): void
    {
        $this->before();
        $this->settings();
        $c = $this->odooHost('a.example.com');
        $this->openOdoo($c);
        $this->odooOrder('a.example.com', 1, '2026-03-01 10:00:00', '10');
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);

        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->artisan('hub:odoo-check')->assertSuccessful();
        $this->assertSame(1, OdooSalesOrder::query()->count());
        $this->assertSame(0, KeyLife::remind());
        $this->assertNull(DefaultConnection::adopt());
        $this->assertSame([], ConnectionPurge::leftovers());
        $this->assertNull(ConnectionPurge::target($c->id));

        $this->get(route('integrations.odoo'))->assertOk()->assertDontSee('البروتوكول<')->assertDontSee('ينتهي المفتاحُ في');
        foreach (['integrations.index', 'settings.edit', 'security.index', 'security.findings', 'alerts.center', 'quality.index'] as $name) $this->get(route($name))->assertOk();

        // الأبوابُ كلُّها: إضافةٌ وتعديلٌ واختبارٌ وتعطيل، والافتراضيُّ من شاشته
        $body = ['name' => 'ثانٍ', 'url' => 'https://b.example.com', 'db' => 'd', 'username' => 'r@example.test', 'key' => 'k'];
        $this->post(route('integrations.odoo.store'), $body + ['protocol' => Odoo::JSON2, 'page_size' => 100])->assertSessionHasNoErrors();
        $two = OdooConnection::query()->where('name', 'ثانٍ')->sole();
        $this->post(route('integrations.odoo.test', $two->id))->assertSessionHasNoErrors()->assertSessionHas('ok');
        $this->put(route('integrations.odoo.update', $two->id), ['name' => 'ثالث', 'key' => ''] + $body)->assertSessionHasNoErrors();
        $this->assertSame('k', $two->fresh()->key_cipher);
        $this->post(route('integrations.odoo.toggle', $two->id))->assertSessionHasNoErrors();
        $this->post(route('integrations.odoo.defaults'), $body)->assertSessionHasNoErrors();
        $this->assertSame('https://b.example.com', setting('odoo.url'));
        $this->post(route('settings.odoo.test'))->assertSessionHasNoErrors();

        // إذنُ الوجهة يلزمه جدولُه: يُقال ذلك ولا يُحفظ الاتصال
        $this->app->instance('hub.dns', fn (string $h) => ['10.20.30.5']);
        $this->post(route('integrations.odoo.store'), ['url' => 'https://erp.company.example', 'private' => 1] + $body)->assertSessionHasErrors(['url' => 'رُفض الرابط: لم تُشغَّل هجرةُ هذه الميزة بعد']);
        $this->app->instance('hub.dns', fn (string $h) => ['93.184.216.34']);
        $this->assertSame(2, OdooConnection::query()->count());

        // الحذفُ: ما فيه بياناتٌ يُرفض هنا أيضاً ويُدلّ على التعطيل، والفارغُ يُحذف
        $this->delete(route('integrations.odoo.destroy', $c->id))->assertSessionHasErrors('conn');
        $this->assertNotNull(OdooConnection::query()->find($c->id));
        $this->assertSame(1, OdooSalesOrder::query()->count());
        $this->delete(route('integrations.odoo.destroy', $two->id))->assertSessionHasNoErrors();
        $this->assertNull(OdooConnection::query()->find($two->id));
    }

    /** الرجوعُ عن الهجرة لا يُبقي صفَّ الإعدادات خادماً ثانياً بلا مفتاح، ولا يمحو ما استُورد */
    public function test_الرجوع_عن_الهجرة_ثم_العودة_إليها(): void
    {
        $this->settings('a.example.com');
        $this->odooHost('a.example.com')->forceDelete();
        $c = DefaultConnection::adopt();
        $this->openOdoo($c);
        $this->odooOrder('a.example.com', 1, '2026-03-01 10:00:00', '10');
        MirrorSync::run($c->fresh(), 20);
        $this->assertSame(1, OdooSalesOrder::query()->count());

        $this->before();
        $this->assertSame(0, OdooConnection::query()->count());
        $this->assertCount(1, Odoo::connections());
        $this->assertSame(7, Odoo::for(null)->login());
        $this->actingAs($this->owner)->get(route('integrations.odoo'))->assertOk();
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->assertSame(1, OdooSalesOrder::query()->count());

        $this->after();
        $again = DefaultConnection::adopt();
        $this->assertNotSame($c->id, $again?->id);
        $this->assertSame([$c->id], array_map(fn (array $x) => $x['c']->id, ConnectionPurge::leftovers()));
        $this->get(route('integrations.odoo'))->assertOk()->assertSee('امسح ما بقي');
    }

    /** الشيفرةُ السابقة على قاعدةٍ شُغّلت هجرتُها: ترى صفَّ الإعدادات خادماً كغيره، فيُعطَّل أو يُحذف من شاشتها. ثم تعود هذه النسخة */
    public function test_ما_فعلته_شاشةُ_النسخة_السابقة_بصفّ_الإعدادات_لا_يوقف_هذه(): void
    {
        $this->settings('a.example.com');
        $this->odooHost('a.example.com')->forceDelete();
        $c = DefaultConnection::adopt();
        $hub = $this->openOdoo($c);
        $this->odooOrder('a.example.com', 1, '2026-03-01 10:00:00', '10');
        $this->assertSame('done', MirrorSync::run($c->fresh(), 20)['status']);

        // عُطّل: لا زرَّ له هنا يعيده، فيعود من نفسه بربطه وما استُورد منه
        DB::table('odoo_connections')->where('id', $c->id)->update(['active' => false]);
        $this->assertSame([$c->id, true], [DefaultConnection::adopt()?->id, $c->fresh()->active]);
        $this->assertSame('done', MirrorSync::run($c->fresh(), 20)['status']);
        $this->assertCount(1, MirrorScope::forCompany($hub->id));

        // وحُذف: اتصالٌ محذوفٌ كغيره، تُعرض بقيّتُه لتُمسح. وللإعدادات صفٌّ جديد
        DB::table('odoo_connections')->where('id', $c->id)->update(['deleted_at' => now()]);
        $this->actingAs($this->owner)->post(route('integrations.odoo.defaults'), ['url' => 'https://a.example.com', 'db' => 'd', 'username' => 'r@example.test', 'key' => ''])->assertRedirect()->assertSessionHas('ok');
        $new = OdooConnection::adopted();
        $this->assertNotNull($new);
        $this->assertNotSame($c->id, $new->id);
        $this->assertSame([$c->id], array_map(fn (array $x) => $x['c']->id, ConnectionPurge::leftovers()));
        $this->assertSame(1, OdooSalesOrder::query()->where('connection_id', $c->id)->count());
        $this->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp])->post(route('integrations.odoo.purge', $c->id), ['name' => $c->name])->assertSessionHasNoErrors();
        $this->assertSame([0, $new->id], [OdooSalesOrder::query()->count(), OdooConnection::adopted()?->id]);
    }

    /** اتصالُ الإعدادات لا صفَّ له فلا يُستورد: يُنشأ له صفٌّ عند أوّل فعلٍ عليه، ولا يتغيّر ما يعرض اليوم */
    public function test_الافتراضي_يُتبنّى_قبل_أول_مزامنة_وتبقى_بطاقاته_كما_هي(): void
    {
        $this->odooHost('main.example.com', [1 => ['شركة أودو', 'KWD']])->forceDelete();
        $this->odooOrder('main.example.com', 1, '2026-03-01 10:00:00', '10.125');
        $this->settings();
        $hub = \App\Models\Company::create(['name_ar' => 'شركة المنصّة']);
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        $choices = Odoo::connections();
        $key = Odoo::for(null)->cacheKey('uid');
        $this->get(route('integrations.odoo'))->assertOk()->assertSee('الاتصال الافتراضي')->assertSee('اكتشف الشركات');
        $this->assertSame(0, OdooConnection::query()->count(), 'فتحُ الشاشة أنشأ صفّاً');

        $this->post(route('integrations.odoo.discover', 'default'))->assertSessionHasNoErrors();
        $c = OdooConnection::adopted();
        $this->assertNotNull($c);
        $this->assertSame(['https://main.example.com', 'd', 'r@example.test', true], [$c->url, $c->db, $c->username, $c->active]);
        $s = OdooCompany::query()->sole();
        $this->assertSame($c->id, $s->connection_id);
        $this->post(route('integrations.odoo.map', $s->id), ['company_id' => $hub->id])->assertSessionHasNoErrors();
        $this->post(route('integrations.odoo.feature'), ['company_id' => $hub->id, 'enabled' => 1, 'reason' => 'تجربة'])->assertSessionHasNoErrors();
        $this->post(route('integrations.odoo.sync', 'default'))->assertSessionHasNoErrors();
        $this->assertSame([$c->id], OdooSalesOrder::query()->pluck('connection_id')->all());
        $this->artisan('hub:odoo-sync')->assertSuccessful();

        // بطاقاتُ اليوم: المعرّفُ والقائمةُ ومفاتيحُ الذاكرة والنبضةُ كما كانت، والصفُّ ليس خياراً ثانياً
        $this->assertEquals($choices, Odoo::connections());
        $this->assertSame('default', Odoo::for(null)->id());
        $this->assertSame($key, Odoo::for(null)->cacheKey('uid'));
        $this->assertSame(['default', $key], [Odoo::for($c)->id(), Odoo::for($c)->cacheKey('uid')]);
        $this->assertCount(0, OdooConnection::servers()->get());
        $this->get(route('integrations.index'))->assertOk();

        // ولا سرَّ نُسخ: لا في الصفّ ولا في تسلسله ولا في الشاشة. والمفتاحُ يُقرأ من الإعدادات وقتَ النداء
        $this->assertNull(DB::table('odoo_connections')->where('id', $c->id)->value('key_cipher'));
        $this->hubSetting('odoo.key', 'sk-only-in-settings-991');
        $this->assertStringNotContainsString('sk-only-in-settings-991', json_encode([OdooConnection::adopted(), DB::table('odoo_connections')->get(), Cache::get('odoo')]));
        $this->get(route('integrations.odoo'))->assertOk()->assertDontSee('sk-only-in-settings-991');
        // ولا يُنشأ ثانٍ
        DefaultConnection::adopt();
        $this->assertSame(1, OdooConnection::query()->count());
    }

    public function test_حفظ_الافتراضي_بلا_تغيير_لا_يمحو_حاله_ولا_يخرج_أرقامه(): void
    {
        $this->settings('a.example.com');
        $this->odooHost('a.example.com')->forceDelete();
        $c = DefaultConnection::adopt();
        $this->openOdoo($c);
        $this->odooOrder('a.example.com', 1, '2026-03-01 10:00:00', '10');
        MirrorSync::run($c->fresh(), 20);
        $c->refresh();
        $this->assertSame('ok', $c->health);
        $this->assertNotNull($c->last_ok_at);

        $form = ['url' => 'https://a.example.com', 'db' => 'd', 'username' => 'r@example.test', 'key' => '', 'page_size' => 200];
        $this->actingAs($this->owner)->post(route('integrations.odoo.defaults'), $form)->assertSessionHasNoErrors();
        $c->refresh();
        $this->assertSame(200, $c->page_size);
        $this->assertSame('ok', $c->health, 'حفظٌ بلا تغييرٍ محا حالَ الاتصال');
        $this->assertNotNull($c->last_ok_at);
        // وشرطةٌ في آخر الرابط ليست خادماً آخر
        $this->post(route('integrations.odoo.defaults'), ['url' => 'https://a.example.com/'] + $form)->assertSessionHasNoErrors();
        $this->assertSame(1, OdooSalesOrder::query()->whereNull('removed_at')->count());

        // خادمٌ آخر: ما استُورد من القديم يخرج، ويُقال ذلك، ومن شاشة الإعدادات أيضاً
        $this->post(route('integrations.odoo.defaults'), ['url' => 'https://b.example.com', 'key' => 'k2'] + $form)->assertSessionHasNoErrors()
            ->assertSessionHas('ok', fn (string $v) => str_contains($v, 'خرج ما استُورد'));
        $this->assertSame(0, OdooSalesOrder::query()->whereNull('removed_at')->count());
        $this->assertNull(OdooCompany::query()->sole()->company_id);
        $c->refresh();
        $this->assertSame(['https://b.example.com', null, null], [$c->url, $c->health, $c->last_ok_at]);
    }

    /** إعداداتٌ فُرّغت توقّفٌ لا خادمٌ آخر: يبقى آخرُ ما عُرف. ومن أعادها كما كانت عاد كلُّ شيءٍ كما كان، ومن كتب غيرَها فغيرُها */
    public function test_إعداداتٌ_فُرّغت_يبقى_آخرُ_ما_عُرف_من_هويّتها(): void
    {
        $this->app->instance('hub.dns', fn (string $h) => $h === 'erp.inside.example' ? ['10.20.30.5'] : ['93.184.216.34']);
        $this->odooHost('erp.inside.example')->forceDelete();
        $this->odooHost('b.example.com')->forceDelete();
        $this->actingAs($this->owner)->withSession(['stepup.ok_until' => now()->addMinutes(10)->timestamp]);
        $form = ['url' => 'https://erp.inside.example', 'db' => 'd', 'username' => 'r@example.test', 'key' => 'k'];
        $this->post(route('integrations.odoo.defaults'), $form + ['private' => 1])->assertSessionHasNoErrors();
        $this->post(route('integrations.odoo.route', 'default'), ['reason' => 'خادمُنا', 'seen' => PrivateRoute::seen(PrivateRoute::of('default'))])->assertSessionHasNoErrors();
        $c = DefaultConnection::adopt();
        $this->openOdoo($c);
        $this->odooOrder('erp.inside.example', 1, '2026-03-01 10:00:00', '10');
        $this->assertSame('done', MirrorSync::run($c->fresh(), 20)['status']);
        $kept = fn () => [(string) $c->fresh()->url, (string) $c->fresh()->db, OdooSalesOrder::query()->whereNull('removed_at')->count(), OdooCompany::query()->whereNotNull('company_id')->count(), PrivateRoute::of('default')?->allowed_at !== null];
        $all = ['https://erp.inside.example', 'd', 1, 1, true];
        $this->assertSame($all, $kept());

        // تُفرَّغ واحداً واحداً، ولا يُنادى خادمٌ لا إعداداتَ له، ولا يخرج شيء
        foreach (['odoo.url', 'odoo.db', 'odoo.user', 'odoo.key'] as $k) {
            $this->artisan('hub:set', ['key' => $k, 'value' => ''])->assertSuccessful();
            $this->assertSame($all, $kept(), $k);
        }
        $this->assertFalse(Odoo::configured());
        $calls = count($this->odooCalls);
        $this->artisan('hub:odoo-sync')->assertSuccessful();
        $this->artisan('hub:odoo-check')->assertSuccessful();
        $this->assertSame([$all, $calls], [$kept(), count($this->odooCalls)]);
        $this->assertNull($c->fresh()->rights, 'لم يُسأل أودو عن مفتاحٍ لا وجودَ له، فلا يُقال إنه لم يُجب');
        // والبطاقةُ لا تقول «يعمل» لأن آخرَ قراءةٍ نجحت، وتقول ما يعيدها، وإذنُ الوجهة المفتوحُ يُغلق منها
        $this->get(route('integrations.odoo'))->assertOk()->assertSee('إعداداتُه ناقصة، فلا يُنادى')->assertSee('أعِد القاعدةَ «d» على https://erp.inside.example')->assertDontSee('يعمل · أودو')
            ->assertDontSee('استورد الآن')->assertSee('أغلق الوجهةَ الخاصة');

        // تعود كما كانت، بلا طلب إذنٍ جديد
        $this->post(route('integrations.odoo.defaults'), $form)->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => ! str_contains($v, 'خرج'));
        $this->assertSame($all, $kept());
        $this->assertSame('done', MirrorSync::run($c->fresh(), 20)['status']);

        // فُرّغ رابطُه وحدَه وبقي مفتاحُه: يعود إلى خادمه بلا مفتاحٍ يُكتب، ولا يُكتب به غيرُ خادمه
        $this->artisan('hub:set', ['key' => 'odoo.url', 'value' => ''])->assertSuccessful();
        $this->post(route('integrations.odoo.defaults'), ['url' => 'https://b.example.com', 'key' => ''] + $form)->assertSessionHasErrors(['key' => Odoo::KEY_OF_ANOTHER]);
        $this->artisan('hub:set', ['key' => 'odoo.url', 'value' => 'https://b.example.com'])->assertFailed();
        $this->post(route('integrations.odoo.defaults'), ['key' => ''] + $form)->assertSessionHasNoErrors();
        $this->assertSame($all, $kept());

        // وتُفرَّغ ثم يُكتب خادمٌ آخر: يخرج ما استُورد من الأوّل ويُقال ذلك، ويسقط إذنُ وجهته
        $this->artisan('hub:set', ['key' => 'odoo.url', 'value' => ''])->assertSuccessful();
        $this->post(route('integrations.odoo.defaults'), ['url' => 'https://b.example.com'] + $form)->assertSessionHasNoErrors()->assertSessionHas('ok', fn (string $v) => str_contains($v, 'خرج ما استُورد'));
        $this->assertSame(['https://b.example.com', 'd', 0, 0, false], $kept());
    }

    /** إعداداتٌ بُدّلت أثناء استيرادٍ جارٍ: التشغيلةُ التالية تُخرج القديمَ قبل أن تكتب من الجديد */
    public function test_تبديل_الإعدادات_أثناء_الاستيراد_لا_يخلط_خادمين(): void
    {
        $this->settings('a.example.com');
        $this->odooHost('a.example.com')->forceDelete();
        $this->odooHost('b.example.com')->forceDelete();
        $c = DefaultConnection::adopt();
        $hub = $this->openOdoo($c);
        $this->odooOrder('a.example.com', 1, '2026-03-01 10:00:00', '10');
        $this->odooOrder('b.example.com', 1, '2026-03-01 10:00:00', '99');
        MirrorSync::run($c->fresh(), 20);

        MirrorSync::locked($c->id, 60, function () {
            $this->actingAs($this->owner)->post(route('settings.update'), ['odoo_url' => 'https://b.example.com', 'odoo_db' => 'd', 'odoo_user' => 'r@example.test', 'odoo_key' => 'k2'])->assertSessionHasNoErrors();

            return ['status' => 'done'];
        });
        // ما زالت أرقامُ القديم ظاهرةً حتى تبدأ التشغيلة، ولا رقمَ من الجديد نُسب إلى ربطه
        $this->assertSame('off', MirrorSync::run($c->fresh(), 20)['status'], 'الربطُ القديم لا يصلح للخادم الجديد');
        $this->assertSame(0, OdooSalesOrder::query()->whereNull('removed_at')->count());
        $this->assertCount(0, MirrorScope::forCompany($hub->id));
        $this->assertSame('https://b.example.com', $c->fresh()->url);
        $this->assertNotContains('b.example.com', array_column($this->odooCalls, 'host'));
        $this->assertNull(PrivateRoute::of('default'));
    }
}
