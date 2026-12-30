<?php

namespace Tests\Feature\Fabric;

use App\Models\Fabric\FabricEntityLink;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * ما تربطه القواعدُ وحدها، وما تسأل عنه، وأنّ المتساويين في شركتين أو متجرين لا يصيران واحداً.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Identity/WhichThingsAreOneTest.php. وما لم يُنقل منه:
 * الحملاتُ والمشاريعُ والأماكنُ والموردون (لا تُربط هنا)، والبحثُ عن العميل بعنوانه في أودو (لا تقرؤه المرآة)، والمفتاحُ
 * الذي في البند وحدَه.
 */
final class WhichThingsAreOneTest extends TestCase
{
    use FabricWorld, RefreshDatabase, ThingsOfTheWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
        $this->openTheFabric();
    }

    public function test_an_order_and_an_article_that_are_equal_in_two_companies_are_two_of_each(): void
    {
        $ours = $this->booksOf($this->ours);
        $theirs = $this->booksOf($this->theirs);
        foreach ([[$this->shop, $ours], [$this->strange, $theirs]] as [$store, $books]) {
            $this->offers($store, 'p1', ['sku' => 'ABC', 'barcode' => self::BAR_CODE]);
            $this->sells($store, '1001');
            $this->booked($books, '1001');
            $this->article($books, 'كريم الورد', 'ABC', self::BAR_CODE);
        }
        foreach (['product', 'order'] as $kind) {
            $this->look($this->ours, $kind);
            $this->look($this->theirs, $kind);
            [$a, $b] = [array_values($this->hanging($this->ours, $kind)), array_values($this->hanging($this->theirs, $kind))];
            $this->assertCount(2, $a, $kind);
            $this->assertCount(2, $b, $kind);
            $this->assertCount(1, array_unique($a), $kind);
            $this->assertCount(1, array_unique($b), $kind);
            $this->assertNotSame($a, $b, $kind);
        }
        $this->assertSame(0, DB::table('fabric_entity_links')->where('state', 'proposed')->count(), 'ولا يُسأل أحدٌ أهما واحد');
        // وكلُّ رابطٍ لمصدرٍ من شركته
        $this->assertSame(0, DB::table('fabric_entity_links as l')->join('connect_sources as s', 's.id', '=', 'l.connect_source_id')->whereColumn('s.company_id', '<>', 'l.company_id')->count());
        $this->assertSame(0, DB::table('fabric_entity_links as l')->join('fabric_entities as e', 'e.id', '=', 'l.fabric_entity_id')->whereColumn('e.company_id', '<>', 'l.company_id')->count());
    }

    public function test_one_order_number_in_two_stores_is_two_orders_while_an_article_is_one(): void
    {
        foreach ([$this->shop, $this->other] as $at => $store) {
            $this->offers($store, "p{$at}", ['sku' => 'ABC', 'name' => 'كريم الورد 50 مل']);
            $this->sells($store, '1001');
        }
        foreach (['product', 'order', 'customer'] as $kind) $this->look($this->ours, $kind);

        $this->assertSame([], $this->hanging($this->ours, 'order'));
        $this->assertCount(0, $this->questions($this->ours));
        $this->assertNotNull($this->thingOf($this->ours, 'product', $this->shop, 'p:p0'));
        $this->assertSame($this->thingOf($this->ours, 'product', $this->shop, 'p:p0'), $this->thingOf($this->ours, 'product', $this->other, 'p:p1'));
        $linked = $this->questions($this->ours, FabricEntityLink::LINKED)->firstWhere('key', 'p:p1');
        $this->assertSame(['code', 'same_sku', 1, 'certain'], [$linked->way, $linked->rule, $linked->rule_version, $linked->sureness]);
        $this->assertSame(['same_sku', 'abc', 'abc'], [$linked->evidence[0]['code'], $linked->evidence[0]['ours'], $linked->evidence[0]['theirs']]);
    }

    public function test_a_sku_that_stands_twice_on_one_side_is_only_asked_about(): void
    {
        $this->offers($this->shop, 'p1', ['sku' => 'ABC', 'name' => 'كريم الورد']);
        $this->offers($this->shop, 'p2', ['sku' => 'abc ', 'name' => 'صابون الليمون']);
        $this->offers($this->other, 'q1', ['sku' => 'ABC', 'name' => 'شمعة زرقاء']);
        $came = $this->look($this->ours, 'product');

        $this->assertSame([0, 2], [$came->linked, $came->asked]);
        foreach ($this->questions($this->ours) as $question) {
            $this->assertSame(['same_sku', 'likely'], [$question->rule, $question->sureness]);
            $this->assertSame(['stands_more_than_once'], self::codes($question->against));
        }
        // ما سُئل عنه ليس مربوطاً
        $this->assertCount(count($this->hanging($this->ours, 'product')), array_unique($this->hanging($this->ours, 'product')));
        $again = $this->look($this->ours, 'product');
        $this->assertSame([0, 0, 0, 0, 0], [$again->linked, $again->joined, $again->asked, $again->withdrawn, $again->let], 'والنظرةُ الثانيةُ لا تغيّر شيئاً');
    }

    public function test_a_bar_code_joins_only_where_its_check_digit_is_right_and_nothing_speaks_against_it(): void
    {
        $this->offers($this->shop, 'p1', ['barcode' => self::BAR_CODE, 'name' => 'كريم الورد']);
        $this->offers($this->other, 'q1', ['barcode' => '0' . self::BAR_CODE, 'name' => 'بلسم الليل']);
        $this->offers($this->shop, 'p2', ['barcode' => '9501101530004', 'name' => 'صابون الليمون']);
        $this->offers($this->other, 'q2', ['barcode' => '9501101530004', 'name' => 'شمعة زرقاء']);
        // رمزٌ واحدٌ وباركودان صحيحان: استُعمل مرّتين
        $this->offers($this->shop, 'p3', ['sku' => 'SER-9', 'barcode' => '4006381333931', 'name' => 'شاي أخضر']);
        $this->offers($this->other, 'q3', ['sku' => 'SER-9', 'barcode' => '5012345678900', 'name' => 'طاولة بلوط']);
        // باركودٌ يطبعه المتجرُ لنفسه يبدأ باثنين
        $this->offers($this->shop, 'p4', ['barcode' => '2000000000015', 'name' => 'زيت الزيتون']);
        $this->offers($this->other, 'q4', ['barcode' => '2000000000015', 'name' => 'مصباح نحاس']);
        $this->look($this->ours, 'product');

        $this->assertNotNull($this->thingOf($this->ours, 'product', $this->shop, 'p:p1'));
        $this->assertSame($this->thingOf($this->ours, 'product', $this->shop, 'p:p1'), $this->thingOf($this->ours, 'product', $this->other, 'p:q1'));
        $this->assertNull($this->thingOf($this->ours, 'product', $this->shop, 'p:p2'));
        $this->assertNull($this->thingOf($this->ours, 'product', $this->other, 'p:q3'));
        $asked = $this->questions($this->ours)->map(static fn (FabricEntityLink $one): array => [$one->rule, self::codes($one->against)])->sortBy(0)->values()->all();
        $this->assertSame([['same_gtin', ['made_in_house']], ['same_sku', ['bar_code_differs']]], $asked);
    }

    public function test_a_name_is_a_question_and_says_what_speaks_against_it(): void
    {
        $this->offers($this->shop, 'p1', ['name' => 'كريم الورد الليليّ 50 مل', 'price' => '5']);
        $this->offers($this->other, 'q1', ['name' => 'كريم الورد الليلي - 100 مل', 'price' => '9']);
        $this->look($this->ours, 'product');
        $question = $this->questions($this->ours)->sole();

        $this->assertSame(['rule', 'like_name', 'weak'], [$question->way, $question->rule, $question->sureness]);
        $this->assertSame(['price_differs', 'size_differs'], self::codes($question->against));
        $this->assertNull($this->thingOf($this->ours, 'product', $this->other, $question->key), 'المحتملُ لا يقوم على الشيء');
        $this->assertCount(1, $this->hanging($this->ours, 'product'));
    }

    public function test_what_stands_in_odoo_is_found_by_its_code_and_two_articles_of_one_server_never_become_one(): void
    {
        $books = $this->booksOf($this->ours);
        $this->article($books, 'كريم الورد', 'ABC');
        $this->article($books, 'صابون الليمون', null, self::BAR_CODE);
        // صنفٌ في المتجر يحمل رمزَ هذا وباركودَ ذاك
        $this->offers($this->shop, 'p1', ['sku' => 'ABC', 'barcode' => self::BAR_CODE, 'name' => 'شيء آخر']);
        $this->look($this->ours, 'product');
        $hangs = $this->hanging($this->ours, 'product');

        $this->assertCount(2, $hangs, 'صنفُ المتجر وواحدٌ من الاثنين');
        $this->assertCount(1, array_filter(array_keys($hangs), static fn (string $key): bool => str_starts_with($key, self::odoo($books))));
        $this->assertSame(['two_in_one_origin'], self::codes($this->questions($this->ours)->sole()->against));
    }

    public function test_an_order_odoo_names_is_one_with_it_unless_two_stores_have_the_number_or_something_differs(): void
    {
        $books = $this->booksOf($this->ours);
        [$clear, $twice, $amount, $late] = [$this->booked($books, '2001'), $this->booked($books, '1001'), $this->booked($books, '2002', '99'), $this->booked($books, '2003', '12.5', ['order_day' => '2026-03-20'])];
        foreach (['2001', '1001', '2002', '2003', '3000'] as $key) $this->sells($this->shop, $key);
        $this->sells($this->other, '1001');
        $done = $this->look($this->ours, 'order');

        $this->assertSame([2, 4], [$done->linked, $done->asked]);
        $this->assertNotNull($this->thingOf($this->ours, 'order', $books, $clear));
        $this->assertSame($this->thingOf($this->ours, 'order', $this->shop, '2001'), $this->thingOf($this->ours, 'order', $books, $clear));
        foreach ([$twice, $amount, $late] as $one) $this->assertNull($this->thingOf($this->ours, 'order', $books, $one));
        $this->assertNull($this->thingOf($this->ours, 'order', $this->shop, '3000'), 'ما لا أمرَ له لا صفَّ له');
        $against = $this->questions($this->ours)->flatMap(static fn (FabricEntityLink $one): array => self::codes($one->against))->sort()->values()->all();
        $this->assertSame(['amount_differs', 'day_differs', 'stands_more_than_once', 'stands_more_than_once'], $against);
        // والأثقلُ مالاً يُعرف
        $this->assertSame(['12.500000', 'KWD'], [self::amount($this->questions($this->ours)[0]->worth), $this->questions($this->ours)[0]->currency]);
    }

    /** المقارنةُ بما كُتب، لا بشكله: `#` وحالةُ الأحرف والأرقامُ العربيّة */
    public function test_the_number_is_found_however_it_was_written(): void
    {
        $books = $this->booksOf($this->ours);
        foreach (['#2001' => '2001', 'Web-2002' => 'web-2002', '٢٠٠٣' => '2003', '#KW2004' => 'kw2004'] as $said => $ref) {
            $this->sells($this->shop, "k{$ref}", ['number' => (string) $said]);
            $this->booked($books, $ref);
        }
        $this->assertSame(8, $this->look($this->ours, 'order')->linked);
    }

    public function test_a_cancelled_trial_or_gone_order_is_linked_to_nothing(): void
    {
        $books = $this->booksOf($this->ours);
        $this->sells($this->shop, '2001', ['is_test' => true]);
        $this->sells($this->shop, '2002');
        $this->takeIn($this->shop, 'orders', $this->gone('2002', '2026-03-03T10:00:00Z'));
        foreach (['2001', '2002'] as $ref) $this->booked($books, $ref);
        $removed = $this->booked($books, '2003', '12.5', ['removed_at' => now()]);
        $this->sells($this->shop, '2003');
        $this->assertSame([0, 0], [($done = $this->look($this->ours, 'order'))->linked, $done->asked]);
        $this->assertNull($this->thingOf($this->ours, 'order', $books, $removed));
    }

    public function test_an_order_that_came_from_a_marketplace_is_the_one_it_names(): void
    {
        $this->sells($this->other, 'MP-77', ['number' => '406-77']);
        $this->sells($this->shop, '5001', ['refs' => ['marketplace' => '406-77']]);
        // واثنان يسمّيان واحداً: سؤال
        $this->sells($this->other, 'MP-78', ['number' => '406-78']);
        foreach (['5002', '5003'] as $key) $this->sells($this->shop, $key, ['refs' => ['marketplace' => '406-78']]);
        $this->look($this->ours, 'order');

        $this->assertNotNull($this->thingOf($this->ours, 'order', $this->shop, '5001'));
        $this->assertSame($this->thingOf($this->ours, 'order', $this->shop, '5001'), $this->thingOf($this->ours, 'order', $this->other, 'MP-77'));
        $asked = $this->questions($this->ours);
        $this->assertCount(2, $asked);
        foreach ($asked as $one) $this->assertSame(['marketplace_number', ['stands_more_than_once']], [$one->rule, self::codes($one->against)]);
    }

    /** بصمةُ العميل لا تكفي وحدها، ولا اسمُه يُقرأ: يُعرف من طلباته التي عُرفت أوامرُها */
    public function test_a_customer_is_found_in_odoo_by_their_orders_and_only_their_number_there_is_written(): void
    {
        $books = $this->booksOf($this->ours);
        [$noor, $desk, $sami] = [$this->partner($books, 'نور المخترعة'), $this->partner($books, 'مكتب مشترك'), $this->partner($books, 'سامي المخترع')];
        $address = $this->partner($books, 'عنوان نور', $noor);
        foreach ([['1', 'noor@customer.example', $noor], ['2', 'noor@customer.example', $address], ['3', 'one@customer.example', $desk], ['4', 'one@customer.example', $desk], ['5', 'two@customer.example', $desk], ['6', 'once@customer.example', $sami]] as [$key, $who, $partner]) {
            $this->sells($this->shop, "10{$key}", ['customer' => $this->customer($who)]);
            $this->booked($books, "10{$key}", '12.5', ['partner_odoo_id' => $partner]);
        }
        $this->look($this->ours, 'order');
        $this->look($this->ours, 'customer');

        $this->assertNotNull($this->thingOf($this->ours, 'customer', $books, (string) $noor));
        $this->assertSame($this->thingOf($this->ours, 'customer', $this->shop, $this->customer('noor@customer.example')), $this->thingOf($this->ours, 'customer', $books, (string) $noor));
        // اثنان على سجلٍّ واحد، ومن طلب مرّة: لا يُعرف من هما ولا يُسأل عنهما أحد
        $this->assertNull($this->thingOf($this->ours, 'customer', $books, (string) $desk));
        $this->assertNull($this->thingOf($this->ours, 'customer', $books, (string) $sami));
        $this->assertCount(0, $this->questions($this->ours));
        foreach (DB::table('fabric_entity_links')->get() as $row) $this->assertStringNotContainsString('المخترع', json_encode($row, JSON_UNESCAPED_UNICODE));

        // متجرٌ يقيّد كلَّ طلباته على عميلٍ واحدٍ لا يقول من هو أحد
        $lump = $this->booksOf($this->theirs);
        $cash = $this->partner($lump, 'مبيعات المتجر');
        foreach (['201', '202'] as $key) {
            $this->sells($this->strange, $key, ['customer' => $this->customer('noor@customer.example', $this->theirs)]);
            $this->booked($lump, $key, '12.5', ['partner_odoo_id' => $cash]);
        }
        $this->look($this->theirs, 'order');
        $this->look($this->theirs, 'customer');
        $this->assertCount(4, $this->hanging($this->theirs, 'order'));
        $this->assertSame([], $this->hanging($this->theirs, 'customer'));
    }

    /** المرآةُ مطفأةٌ لهذه الشركة: لا يُقرأ منها شيء، ولا تُفكّ روابطُ لم يعد يُعرف عنها شيء */
    public function test_without_the_mirror_or_the_feature_nothing_is_read_and_nothing_is_undone(): void
    {
        $books = $this->booksOf($this->ours);
        $this->sells($this->shop, '2001');
        $this->booked($books, '2001');
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->ours->id, false, 'تجربة');
        $this->assertSame(0, $this->look($this->ours, 'order')->linked);

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->ours->id, true, 'تجربة');
        $this->assertSame(2, $this->look($this->ours, 'order')->linked);
        $was = $this->hanging($this->ours, 'order');
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $this->ours->id, false, 'تجربة');
        $this->assertSame(0, $this->look($this->ours, 'order')->let);
        CompanyFeatures::set($this->owner, 'connect.sources', (string) $this->ours->id, false, 'تجربة');
        $this->sells($this->shop, '2002');
        $this->booked($books, '2002');
        $this->assertSame([0, 0], [($off = $this->look($this->ours, 'order'))->linked, $off->let]);
        $this->assertSame($was, $this->hanging($this->ours, 'order'));
    }

    /** ما جدّ في الساعة وحدَه يصل إلى ما تصل إليه الليلةُ كلُّها */
    public function test_what_is_new_is_looked_at_by_itself_and_comes_to_the_same(): void
    {
        $books = $this->booksOf($this->ours);
        $this->sells($this->shop, '2001');
        $this->booked($books, '2001');
        $this->travel(5)->hours();
        $since = CarbonImmutable::now('UTC')->subHour();
        $this->sells($this->shop, '2002');
        $this->booked($books, '2003');
        $this->assertSame(0, $this->look($this->ours, 'order', $since)->linked, 'لا واحدَ من الاثنين له ثانٍ بعد');
        $this->travel(5)->minutes();
        $this->booked($books, '2002');
        $this->sells($this->shop, '2003');
        $this->assertSame(4, $this->look($this->ours, 'order', $since)->linked);
        $this->assertNull($this->thingOf($this->ours, 'order', $this->shop, '2001'), 'القديمُ لليل');
        $this->assertSame(2, $this->look($this->ours, 'order')->linked);
        $this->assertCount(6, $this->hanging($this->ours, 'order'));
        $this->assertCount(3, array_unique($this->hanging($this->ours, 'order')));
    }

    /** اتصالٌ واحدٌ فيه شركتان: لا يُعرض على إحداهما صنفٌ لا حركةَ له عندها */
    public function test_an_article_of_a_shared_odoo_server_is_not_shown_to_a_company_that_never_moved_it(): void
    {
        $ours = $this->booksOf($this->ours);
        $theirs = $this->booksOf($this->theirs, (string) $ours->connection_id, 2);
        $secret = $this->article($ours, 'صنف لا يخصّهم', 'ABC');
        $moved = $this->article($ours, 'صنف يبيعونه', 'XYZ');
        DB::table('odoo_sales_order_lines')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'connection_id' => $theirs->connection_id, 'odoo_company_id' => $theirs->id, 'odoo_id' => 1, 'order_id' => (string) \Illuminate\Support\Str::uuid(), 'order_odoo_id' => 1, 'product_odoo_id' => (int) $moved, 'price_subtotal' => '1', 'currency_code' => 'KWD']);
        $this->offers($this->strange, 'p1', ['sku' => 'ABC', 'name' => 'شيء عندهم']);
        $this->offers($this->strange, 'p2', ['sku' => 'XYZ', 'name' => 'شيء ثانٍ عندهم']);
        $this->look($this->theirs, 'product');

        $this->assertNull($this->thingOf($this->theirs, 'product', $theirs, $secret));
        $this->assertNotNull($this->thingOf($this->theirs, 'product', $theirs, $moved));
        $this->assertCount(0, $this->questions($this->theirs));
    }
}
