<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\WhatItWouldChange;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Figures\StoreSales;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\InformationArchitecture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ReadsAPage;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/** «المطلوب في المتاجر» على شاشته وبجانب المفوتر: من الرقم إلى سجلّاته ومصدرها ووقتها (A-053)، ولا يُجمع مع غيره (B-016) */
class TheStoreSalesScreenTest extends TestCase
{
    use FabricWorld, MoneyOnItsWay, ReadsAPage, RefreshDatabase, ThingsOfTheWorld;

    private const DAYS = ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-24'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->shop->update(['name' => 'متجر الواحة', 'given_at' => '2026-01-01 08:00:00']);
        $this->other->update(['name' => 'سوق الخليج', 'kind' => 'marketplace', 'given_at' => '2026-01-01 08:00:00']);
        $this->allWasRead();
        $this->ordered($this->shop, '1', '1200.500', '2026-05-04', ['number' => '#1', 'refs' => ['marketplace' => 'm1']]);
        $this->ordered($this->shop, '2', '7', '2026-05-20', ['number' => '#2']);
        $this->ordered($this->other, 'm1', '1200.500', '2026-05-04');
        $this->ordered($this->other, 'm9', '30', '2026-05-20');
        $this->look($this->ours, 'order');
        $this->actingAs($this->owner);
    }

    /** @param list<ConnectSource> $sources */
    private function approved(array $sources, string $from = '2026-05-01'): void
    {
        $ids = array_map(static fn (ConnectSource $one): string => (string) $one->id, $sources);
        $its = $this->app->make(WhatItWouldChange::class)->of($this->owner, (string) $this->ours->id, Facts::ORDERED, $from, null, $ids);
        $this->app->make(Authorities::class)->decide($this->owner, (string) $this->ours->id, Facts::ORDERED, $from, null, $ids, 'المتجر أصل الطلب', $its['seen'], $its['compared']);
    }

    /** @param array<string, mixed> $x */
    private function page(array $x = []): string
    {
        return route('storesales.index', $x + ['company' => (string) $this->ours->id] + self::DAYS);
    }

    public function test_without_an_approved_one_each_store_stands_alone_and_nothing_is_summed(): void
    {
        $words = self::words($this->get($this->page())->assertOk()->getContent());
        foreach (['لم يُعتمد متكلم', 'اعتمد من يتكلم عن المطلوب', 'متجر الواحة', '1,207.500 د.ك', 'سوق الخليج', '1,230.500 د.ك', 'وحده', 'الطلبات خلف هذه الأرقام'] as $said) $this->assertStringContainsString($said, $words, $said);
        foreach (['2,438', '1,237.500'] as $never) $this->assertStringNotContainsString($never, $words, 'لا مجموع');
        // ومن سوى المالك يُقال له لمن القرار، بلا رابطٍ لا يفتحه
        $this->actingAs($this->reader(['fin'], [$this->ours]))->get($this->page())->assertOk()->assertSee('الاعتماد للمالك')->assertDontSee(route('sourcerules.index'), false);
    }

    public function test_from_the_figure_to_its_records_and_where_each_came_from(): void
    {
        $this->approved([$this->shop, $this->other]);
        $html = $this->get($this->page())->assertOk()->getContent();
        $words = self::words($html);
        foreach (['1,237.500 د.ك', '3 طلبات، كلٌّ منها مرة واحدة، وذُكر طلب واحد في متجر آخر فلم يُعدّ ثانية', 'المعتمد 2026-05-01 إلى 2026-05-24: متجر الواحة، وسوق الخليج. المتجر أصل الطلب', 'قُرئ كاملاً حتى', 'الطلبات التي جُمعت'] as $said) $this->assertStringContainsString($said, $words, $said);
        $record = route('sourcereview.record', ['dataset' => 'orders', 'source' => $this->shop->id, 'key' => '1']);
        $this->assertStringContainsString(e($record), $html);
        $this->assertStringNotContainsString('key=m1', $html, 'ما ذُكر ثانيةً ليس في السجلّات');
        $words = self::words($this->get($record)->assertOk()->getContent());
        foreach (['متجر الواحة', '1,200.500 د.ك', 'والطلب نفسه في: سوق الخليج'] as $said) $this->assertStringContainsString($said, $words, $said);

        // متجرٌ وحدَه: رقمُه كلُّه، ولا مجموعَ ولا اعتماد
        $alone = self::words($this->get($this->page(['source' => (string) $this->other->id]))->assertOk()->getContent());
        $this->assertStringContainsString('سوق الخليج وحده', $alone);
        $this->assertStringContainsString('1,230.500 د.ك', $alone);
        $this->assertStringNotContainsString('1,237.500', $alone);
    }

    /** قراءةٌ لم تبلغ آخرَ الأيّام: الرقمُ أقلُّ، ويُقال من نقص */
    public function test_a_store_not_read_to_the_end_is_said_beside_the_figure(): void
    {
        $this->approved([$this->shop]);
        $this->allWasRead('2026-05-10 09:00:00');
        $words = self::words($this->get($this->page())->assertOk()->getContent());
        $this->assertStringContainsString('الرقم أقل مما طُلب: لم يُقرأ متجر الواحة كاملاً لهذه الأيام', $words);
        $this->assertStringContainsString('وما بعدها من هذه الأيام ليس هنا', $words);
    }

    public function test_beside_the_invoiced_figure_it_is_another_figure_and_is_never_added_to_it(): void
    {
        $books = $this->booksOf($this->ours);
        $this->booksWereRead($books, '2026-05-25 05:00:00');
        // أوّلُ مستندٍ في المرآة قبل الأيّام كلِّها، وأمرٌ واحدٌ ببنده
        $this->booked($books, null, '1', ['order_day' => '2026-01-01']);
        $this->booked($books, '1', '1200.500', ['order_day' => '2026-05-04']);
        $order = DB::table('odoo_sales_orders')->where('odoo_company_id', $books->id)->where('client_ref', '1')->sole();
        DB::table('odoo_sales_order_lines')->insert(['id' => (string) Str::uuid(), 'connection_id' => $books->connection_id, 'odoo_company_id' => $books->id, 'odoo_id' => 5001, 'order_id' => $order->id, 'order_odoo_id' => $order->odoo_id, 'product_odoo_id' => 1, 'price_subtotal' => '1111.250', 'currency_code' => 'KWD']);
        $at = route('companysales.index', ['company' => (string) $this->ours->id, 'metric' => 'sales.confirmed'] + self::DAYS);

        $words = self::words($this->get($at)->assertOk()->getContent());
        $this->assertStringContainsString('1,111.250 د.ك', $words);
        $this->assertStringContainsString('المطلوب في المتاجر للأيام نفسها', $words);
        $this->assertStringContainsString('لم يُعتمد متكلم', $words);
        $this->approved([$this->shop, $this->other]);
        $html = $this->get($at)->assertOk()->getContent();
        foreach (['1,111.250 د.ك', '1,237.500 د.ك', '3 طلبات', 'لا يُجمع هذا مع «المبيعات المؤكدة»'] as $said) $this->assertStringContainsString($said, self::words($html), $said);
        $this->assertStringNotContainsString('2,348.75', $html, 'لا يُجمعان');
        $this->assertStringContainsString(e($this->page()), $html, 'إلى الأيّام نفسها');

        // من لا متجرَ لشركته، وما أُطفئ، لا يظهر له شيء
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->get($at)->assertOk()->assertDontSee('المطلوب في المتاجر للأيام نفسها');
    }

    public function test_who_does_not_read_the_company_reads_no_store_of_it(): void
    {
        $this->approved([$this->shop]);
        $this->ordered($this->strange, 's1', '88', '2026-05-04');
        $stranger = $this->reader(['fin'], [$this->theirs]);
        $this->actingAs($stranger)->get($this->page())->assertNotFound();
        $its = $this->get(route('storesales.index', self::DAYS))->assertOk()->assertSee('88.000')->getContent();
        foreach (['متجر الواحة', 'شركتنا المخترعة', '1,207.500'] as $never) $this->assertMaskedValueAbsent($its, $never);
        // مصدرُ شركةٍ أخرى في رابط شركتنا، ولو كان القارئُ يرى الاثنتين
        $this->actingAs($this->owner)->get($this->page(['source' => (string) $this->strange->id]))->assertNotFound();
        $this->actingAs($this->reader(['tasks'], [$this->ours]))->get($this->page())->assertForbidden();
        foreach (['total', 'amount'] as $field) $this->actingAs($this->reader(['fin'], [$this->ours], ['field_rules' => ['fin' => [$field => 'hide']]]))->get($this->page())->assertForbidden();
        $sales = $this->app->make(StoreSales::class);
        $this->assertNull($sales->beside($stranger, (string) $this->ours->id, '2026-05-01', '2026-05-24'));
        $this->assertNotNull($sales->beside($this->owner, (string) $this->ours->id, '2026-05-01', '2026-05-24'));

        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $this->actingAs($this->owner)->get($this->page())->assertNotFound();
        $this->actingAs($this->reader(['fin'], [$this->ours]))->get(route('storesales.index'))->assertOk()->assertSee('لا شركة من شركاتك فيها متجر متصل بعد');
    }

    public function test_the_menu_offers_it_only_where_a_store_is(): void
    {
        $may = fn (?User $u): bool => InformationArchitecture::make()->guard('store_sales', $u);
        $empty = \App\Models\Company::create(['name_ar' => 'بلا متجر']);
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $empty->id, true, 'تجربة');
        $this->assertSame([true, true, false, false, false], array_map($may, [$this->owner, $this->reader(['fin'], [$this->ours]), $this->reader(['fin'], [$empty]), $this->reader(['tasks'], [$this->ours]), null]));
        // ولا قسمَ لها بجانب المفوتر: «لم يُعتمد متكلم» تُقال حيث يوجد من يُعتمد
        $this->assertNull($this->app->make(StoreSales::class)->beside($this->owner, (string) $empty->id, '2026-05-01', '2026-05-24'));
    }

    /** أيّامٌ مقلوبةٌ تُقال، وما لا معنى له في الرابط لا يُسقط الصفحة */
    public function test_days_that_cannot_be_read_are_said_and_the_month_is_shown(): void
    {
        $this->get(route('storesales.index', ['company' => (string) $this->ours->id, 'period' => 'custom', 'from' => '2026-05-20', 'to' => '2026-05-01']))->assertOk()->assertSee('تعذّرت قراءةُ الفترة');
        foreach ([['period' => 'x'], ['page' => '900'], ['from' => ['a'], 'to' => ['b']], ['source' => ['x']]] as $x) $this->get(route('storesales.index', $x + ['company' => (string) $this->ours->id]))->assertOk();
        $this->get(route('storesales.index', ['company' => 'x']))->assertNotFound();
        $this->get($this->page(['source' => 'x']))->assertNotFound();
        // أيّامٌ بلا طلبات: صفرٌ مقولٌ لا فراغ
        $this->approved([$this->shop], '2026-04-01');
        $this->get(route('storesales.index', ['company' => (string) $this->ours->id, 'period' => 'custom', 'from' => '2026-04-01', 'to' => '2026-04-02']))->assertOk()->assertSee('لا طلبات في هذه الأيام. هذا ما قالته المتاجر');
    }
}
