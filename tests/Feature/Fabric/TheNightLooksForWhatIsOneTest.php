<?php

namespace Tests\Feature\Fabric;

use App\Models\Mirror\OdooProduct;
use App\Models\Mirror\OdooSalesOrder;
use App\Models\Mirror\OdooSyncCursor;
use App\Models\Setting;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Matcher;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\Odoo\MirrorSync;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\FakesOdooServer;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** من استيراد أودو إلى الرابط: الأمرُ المجدول، ومتى يعمل، وما يأتي به أودو ليُعرف به الطلبُ والصنف */
final class TheNightLooksForWhatIsOneTest extends TestCase
{
    use FabricWorld, FakesOdooServer, RefreshDatabase, ThingsOfTheWorld;

    private const HOST = 'odoo.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
        $this->openTheFabric();
        $this->actingAs($this->owner);
    }

    /** رقمُ الطلب عند صاحبه وباركودُ الصنف يصلان من أودو، ثم يربط الأمرُ ما هو واحد */
    public function test_what_odoo_says_of_an_order_and_an_article_reaches_the_link(): void
    {
        $this->bootOdooServer();
        $this->odooExtra = ['sale.order' => ['client_order_ref'], 'product.product' => ['barcode']];
        $books = $this->odooHost(self::HOST);
        $this->odooOrder(self::HOST, 100, '2026-03-02 10:00:00', '12.5', ['client_order_ref' => ' #1001 ']);
        $this->odooOrder(self::HOST, 101, '2026-03-02 10:00:00', '9', ['client_order_ref' => 'اتصل على 9655 000 0000 قبل التوصيل']);
        $this->odooOrder(self::HOST, 102, '2026-03-02 10:00:00', '9', ['client_order_ref' => false]);
        $this->odooOrder(self::HOST, 103, '2026-03-02 10:00:00', '9', ['client_order_ref' => 'نور 5000-0000']);
        $this->odooOrder(self::HOST, 104, '2026-03-02 10:00:00', '9', ['client_order_ref' => 'Order SO-7']);
        $this->odooLine(self::HOST, 200, 100, '12.5');
        $this->odooPut(self::HOST, 'product.product', 40, ['name' => 'كريم الورد', 'default_code' => 'P40', 'barcode' => self::BAR_CODE, 'categ_id' => false, 'active' => true]);
        $this->openOdoo($books, 1, $this->ours);
        $this->assertSame('done', MirrorSync::run($books, 30)['status']);
        // ما فيه رقمُ هاتفٍ ليس رقمَ طلب، ولا يُحفظ
        $this->assertSame(['1001', null, null, null, 'order so-7'], OdooSalesOrder::query()->orderBy('odoo_id')->pluck('client_ref')->all());
        $this->assertSame(self::BAR_CODE, OdooProduct::query()->where('odoo_id', 40)->value('barcode'));

        $this->sells($this->shop, 'k1', ['number' => '1001']);
        $this->offers($this->shop, 'p1', ['name' => 'Rose cream', 'barcode' => self::BAR_CODE]);
        $this->artisan('hub:fabric-match')->expectsOutputToContain('رُبط 4')->assertExitCode(0);
        $this->assertCount(1, array_unique($this->hanging($this->ours, 'order')));
        $this->assertCount(1, array_unique($this->hanging($this->ours, 'product')));
        $this->artisan('hub:fabric-match')->expectsOutputToContain('رُبط 0، وسُئل عن 0، وسقط 0')->assertExitCode(0);
        $this->assertSame('ok', $this->beat());
    }

    /** من له مرآةٌ قبل هذا الإصدار تُقرأ أوامرُه مرّةً أخرى كاملةً، فيُعرف القديمُ أيضاً */
    public function test_orders_read_before_this_field_was_known_are_read_once_more(): void
    {
        $this->bootOdooServer();
        $books = $this->odooHost(self::HOST);
        $this->odooOrder(self::HOST, 100, '2026-03-02 10:00:00', '12.5');
        $this->openOdoo($books, 1, $this->ours);
        $this->assertSame('done', MirrorSync::run($books, 30)['status']);
        $this->assertNull(OdooSalesOrder::query()->sole()->client_ref);

        $this->odooExtra = ['sale.order' => ['client_order_ref']];
        $this->odoo[self::HOST]['sale.order'][100]['client_order_ref'] = '1001';
        // كما كان قبل الإصدار: المؤشّرُ والصفُّ على ما قبله، ولم يتغيّر الأمرُ في أودو بعدها
        OdooSyncCursor::query()->where('connection_id', $books->id)->where('entity', 'orders')->update(['transform_version' => 2]);
        OdooSalesOrder::query()->update(['transform_version' => 2]);
        Cache::flush();   // قائمةُ الحقول محفوظةٌ بنسخة القراءة، والنسخةُ هنا جديدةٌ من أوّلها
        $this->travel(1)->hours();
        $this->assertSame('done', MirrorSync::run($books, 30)['status']);
        $this->assertSame('1001', OdooSalesOrder::query()->sole()->client_ref);
    }

    public function test_the_hour_takes_what_is_new_and_the_night_everything(): void
    {
        $books = $this->booksOf($this->ours);
        $this->sells($this->shop, 'old', ['number' => '1001']);
        $this->booked($books, '1001');
        $this->travel(6)->hours();
        $this->sells($this->shop, 'new', ['number' => '1002']);
        $this->booked($books, '1002');
        DB::table('odoo_sales_orders')->where('client_ref', '1001')->update(['updated_at' => now()->subHours(6)]);

        $this->artisan('hub:fabric-match', ['--new' => true])->expectsOutputToContain('رُبط 2')->assertExitCode(0);
        $this->assertNull($this->thingOf($this->ours, 'order', $this->shop, 'old'));
        $this->assertNotNull($this->thingOf($this->ours, 'order', $this->shop, 'new'));
        $this->artisan('hub:fabric-match')->assertExitCode(0);
        $this->assertNotNull($this->thingOf($this->ours, 'order', $this->shop, 'old'));

        // ومن سمّى نوعاً أو شركةً لا يُمسّ غيرُها
        $this->artisan('hub:fabric-match', ['--kind' => 'supplier'])->assertExitCode(2);
        $this->artisan('hub:fabric-match', ['--company' => (string) $this->theirs->id])->expectsOutputToContain('رُبط 0')->assertExitCode(0);
    }

    /** لا يعمل بلا مصدر، ولا والقدرةُ مطفأة */
    public function test_it_runs_only_where_a_source_said_something_and_the_company_is_on(): void
    {
        $jobs = collect($this->app->make(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'hub:fabric-match'))->values();
        $this->assertSame(['17 * * * *', '24 4 * * *'], $jobs->map(fn ($job) => $job->expression)->all());
        $runs = fn (): array => $jobs->map(fn ($job): bool => $job->filtersPass($this->app))->unique()->values()->all();
        $this->assertSame([[], [false]], [Matcher::due(), $runs()]);
        $this->sells($this->shop, 'k1');
        $this->assertSame([[(string) $this->ours->id], [true]], [Matcher::due(), $runs()]);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->assertSame([[], [false]], [Matcher::due(), $runs()]);

        // ومن طلبها بيده لا يُقرأ له شيء
        $books = $this->booksOf($this->ours);
        $this->booked($books, 'k1');
        $this->artisan('hub:fabric-match', ['--company' => (string) $this->ours->id])->assertExitCode(0);
        $this->assertSame([], $this->hanging($this->ours, 'order'));
    }

    /** عطلُ شركةٍ لا يوقف غيرَها، ويُعرف */
    public function test_one_company_that_fails_does_not_stop_the_other(): void
    {
        $theirs = $this->booksOf($this->theirs);
        $this->sells($this->strange, 'k2', ['number' => '2002']);
        $this->booked($theirs, '2002');
        $this->sells($this->shop, 'k1', ['number' => '1001']);
        DB::listen(function ($query): void {
            if (str_contains($query->sql, 'fabric_entity_links') && in_array((string) $this->ours->id, array_map(static fn ($one): string => is_scalar($one) ? (string) $one : '', $query->bindings), true)) throw new \RuntimeException('عطلٌ مصنوع');
        });
        $this->artisan('hub:fabric-match')->assertExitCode(1);
        $this->assertNotNull($this->thingOf($this->theirs, 'order', $this->strange, 'k2'));
        $this->assertSame('fail', $this->beat());
    }

    /** ما قالته نبضةُ الأمر في لوحة الصحّة */
    private function beat(): string
    {
        return (string) (Setting::query()->where('key', 'heartbeat.fabric-match.meta')->sole()->value['result'] ?? '');
    }
}
