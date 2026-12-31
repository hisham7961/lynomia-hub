<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\Fabric\FabricEntityLink;
use App\Support\Fabric\Identity\Said;
use App\Support\Fabric\Identity\Told;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * الرابطُ يقول بمَ وُجد، ويقوم ما قام ذلك، ويصير إلى الشيء نفسِه بأيِّ ترتيبٍ دخلت الحقائق.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Identity/WhatALinkRestsOnTest.php. وما لم يُنقل منه:
 * الحملات، ورمزُ الصنف الذي في البند وحدَه، والعملاءُ ببريدهم في أودو، واسمُ الشيء (لا اسمَ له هنا أصلاً).
 */
final class WhatALinkRestsOnTest extends TestCase
{
    use FabricWorld, RefreshDatabase, ThingsOfTheWorld;

    private ConnectSource $third;

    private ConnectSource $fourth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-10 12:00:00', 'UTC'));
        $this->openTheFabric();
        [$this->third, $this->fourth] = [$this->sourceOf($this->ours, 'third'), $this->sourceOf($this->ours, 'fourth')];
        $this->actingAs($this->owner);
    }

    /** الثاني جاء بعد أن رُبط الأوّل: يبقى المربوطُ مربوطاً، ويُسأل عن الثاني ولا يُربط */
    public function test_a_second_store_with_the_same_number_is_a_question_whether_seen_by_the_hour_or_by_night(): void
    {
        $books = $this->booksOf($this->ours);
        $order = $this->booked($books, 'so-1001');
        $this->sells($this->shop, 'k1', ['number' => '#SO-1001']);
        $this->look($this->ours, 'order');
        $was = $this->hanging($this->ours, 'order');
        $this->assertCount(2, $was);
        $this->travel(5)->hours();
        $this->sells($this->other, 'k9', ['number' => 'SO-1001 ']);
        foreach (['بالساعة' => CarbonImmutable::now('UTC')->subHour(), 'بالليل' => null] as $when => $since) {
            $this->look($this->ours, 'order', $since);
            $this->assertSame($was, $this->hanging($this->ours, 'order'), $when);
            $this->assertSame(['stands_more_than_once'], self::codes($this->questions($this->ours)->sole()->against), $when);
        }
        $this->assertSame($this->thingOf($this->ours, 'order', $this->shop, 'k1'), $this->thingOf($this->ours, 'order', $books, $order));
    }

    public function test_an_order_two_stores_name_is_nobodys_by_a_rule_though_one_of_them_named_it_long_ago(): void
    {
        $this->sells($this->shop, 'm-1');
        $this->sells($this->other, 'a', ['number' => '7', 'refs' => ['marketplace' => 'M-1']]);
        $this->look($this->ours, 'order');
        $this->assertCount(2, $was = $this->hanging($this->ours, 'order'));
        $this->travel(5)->hours();
        $this->sells($this->third, 'b', ['number' => '8', 'refs' => ['marketplace' => 'M-1']]);
        $this->look($this->ours, 'order', CarbonImmutable::now('UTC')->subHour());

        $this->assertSame($was, $this->hanging($this->ours, 'order'));
        $this->assertContains('stands_more_than_once', self::codes($this->questions($this->ours)->sole()->against));
    }

    public function test_each_variant_is_its_own_article_and_its_code_joins_the_other_store(): void
    {
        foreach (['V1' => 'CREAM-50', 'V2' => 'CREAM-200'] as $variant => $sku) $this->offers($this->shop, $variant, ['product_key' => 'P1', 'variant_key' => $variant, 'sku' => $sku, 'name' => $sku]);
        $this->offers($this->other, 'M1', ['sku' => 'CREAM-50', 'name' => 'Cream small']);
        $this->look($this->ours, 'product');
        $this->assertNotNull($this->thingOf($this->ours, 'product', $this->shop, 'v:V1'));
        $this->assertSame($this->thingOf($this->ours, 'product', $this->shop, 'v:V1'), $this->thingOf($this->ours, 'product', $this->other, 'p:M1'));
        $this->assertNull($this->thingOf($this->ours, 'product', $this->shop, 'v:V2'));
        $this->assertCount(0, $this->questions($this->ours)->where('rule', '!=', 'like_name'));
    }

    public function test_a_link_by_a_code_ends_when_the_code_is_put_right(): void
    {
        foreach ([[$this->shop, 'cream', 'Rose cream'], [$this->other, 'soap', 'Lemon soap'], [$this->third, 'tea', 'Green tea']] as [$store, $key, $name]) $this->offers($store, $key, ['sku' => 'ABC-50', 'name' => $name]);
        $this->look($this->ours, 'product');
        $this->assertCount(3, $this->hanging($this->ours, 'product'));
        $this->assertCount(1, array_unique($this->hanging($this->ours, 'product')));

        $this->travel(1)->days();
        $this->offers($this->shop, 'cream', ['sku' => 'OLD-50', 'name' => 'Rose cream'], '2026-03-05T10:00:00Z');
        $this->offers($this->other, 'soap', ['sku' => 'SOAP-9', 'name' => 'Lemon soap'], '2026-03-05T10:00:00Z');
        $this->assertSame(2, $this->look($this->ours, 'product')->let);
        $this->assertCount(1, $this->hanging($this->ours, 'product'), 'لا أحدَ من الثلاثة هو الآخرُ بعد');
        $this->assertSame(2, DB::table('fabric_entity_links')->where('state', FabricEntityLink::UNDONE)->where('why', 'evidence_gone')->count(), 'وما كان يُعرف');
        $again = $this->look($this->ours, 'product');
        $this->assertSame([0, 0, 0], [$again->linked, $again->joined, $again->let], 'وهناك يبقى');

        // ثم يعود الرمزُ فيعود الرابط
        $this->offers($this->other, 'soap', ['sku' => 'ABC-50', 'name' => 'Lemon soap'], '2026-03-06T10:00:00Z');
        $this->look($this->ours, 'product');
        $this->assertSame($this->thingOf($this->ours, 'product', $this->third, 'p:tea'), $this->thingOf($this->ours, 'product', $this->other, 'p:soap'));
    }

    public function test_an_order_that_went_or_was_named_otherwise_lets_go_of_its_other_half(): void
    {
        $books = $this->booksOf($this->ours);
        foreach (['2001', '2002', '2003', '2004'] as $key) {
            $this->sells($this->shop, $key);
            $this->booked($books, $key);
        }
        $this->look($this->ours, 'order');
        $this->assertCount(8, $this->hanging($this->ours, 'order'));
        $this->takeIn($this->shop, 'orders', $this->gone('2001', '2026-03-05T10:00:00Z'));
        DB::table('odoo_sales_orders')->where('client_ref', '2002')->update(['removed_at' => now()]);
        DB::table('odoo_sales_orders')->where('client_ref', '2003')->update(['client_ref' => '9999']);
        // ما انتهت مدّةُ حفظه لا يقول شيئاً، فلا يُفكّ به رابط
        DB::table('fabric_orders')->where('key', '2004')->delete();
        $this->assertSame(3, $this->look($this->ours, 'order')->let);

        $left = $this->hanging($this->ours, 'order');
        $of = static fn (int $thing): int => count(array_keys($left, $thing, true));
        $kept = $this->thingOf($this->ours, 'order', $this->shop, '2004');
        $this->assertSame(2, $of((int) $kept));
        $this->assertCount(5, $left);
    }

    public function test_what_a_person_takes_back_no_rule_does_again_and_what_came_by_it_leaves_with_it(): void
    {
        $this->offers($this->shop, 'a1', ['sku' => 'AAA-1', 'name' => 'Rose cream']);
        $this->offers($this->other, 'b1', ['sku' => 'BBB-2', 'name' => 'Lemon soap']);
        $this->offers($this->third, 'c1', ['sku' => 'CCC-3', 'name' => 'Oak table']);
        $said = fn (ConnectSource $source, string $key): Said => $this->app->make(Told::class)->products((string) $this->ours->id)["source:{$source->id}|p:{$key}"];
        $change = $this->things()->join((string) $this->ours->id, 'product', $said($this->shop, 'a1'), $said($this->other, 'b1'), $this->owner, 'هما واحد');
        [$stays, $goes] = [$change->fabric_entity_id, (int) $change->other_entity_id];

        // الليلُ يعلّق عليه صنفَ أودو برمز الصابون، وآخرَ بباركود الكريم، وثالثاً صار رمزُه رمزَ الصابون
        $books = $this->booksOf($this->ours);
        $ofSoap = $this->article($books, 'صابون في أودو', 'BBB-2');
        $this->offers($this->fourth, 'd1', ['barcode' => self::BAR_CODE, 'name' => 'Something']);
        $this->offers($this->shop, 'a1', ['sku' => 'AAA-1', 'barcode' => self::BAR_CODE, 'name' => 'Rose cream'], '2026-03-05T10:00:00Z');
        $this->offers($this->third, 'c1', ['sku' => 'BBB-2', 'name' => 'Oak table'], '2026-03-05T10:00:00Z');
        $this->look($this->ours, 'product');
        $this->assertCount(5, $this->hanging($this->ours, 'product'));
        $this->assertCount(1, array_unique($this->hanging($this->ours, 'product')));

        // ثلاثةٌ يقولون رمزاً واحداً: كلٌّ منهم يحفظ الاثنين معه، فلا يتوقّف الرجوعُ على أيِّهم قورن أوّلاً
        $hangs = DB::table('fabric_entity_links')->whereNotNull('live_key')->get()->keyBy(static fn (object $row): string => "{$row->origin}|{$row->key}");
        [$table, $sold, $soap] = ["source:{$this->third->id}|p:c1", self::odoo($books) . "|{$ofSoap}", "source:{$this->other->id}|p:b1"];
        $this->assertEqualsCanonicalizing([$sold, $soap], array_keys(json_decode($hangs[$table]->told, true)));
        $this->assertEqualsCanonicalizing([$table, $soap], array_keys(json_decode($hangs[$sold]->told, true)));

        $this->things()->undo($change, $this->decides($stays, 'كان خطأً'));
        foreach (['في الحال', 'وبعد الليل'] as $when) {
            $of = fn (ConnectSource|\App\Models\Mirror\OdooCompany $origin, string $key): ?int => $this->thingOf($this->ours, 'product', $origin, $key);
            $this->assertSame([$stays, $goes, $goes, $goes, $stays], [$of($this->shop, 'p:a1'), $of($this->other, 'p:b1'), $of($this->third, 'p:c1'), $of($books, $ofSoap), $of($this->fourth, 'p:d1')], $when);
            $this->look($this->ours, 'product');
        }
        // ولا حين يتكلّم رمزٌ بعدها
        $this->offers($this->shop, 'a1', ['sku' => 'BBB-2', 'name' => 'Rose cream'], '2026-03-06T10:00:00Z');
        $this->look($this->ours, 'product');
        $this->assertNotSame($this->thingOf($this->ours, 'product', $this->shop, 'p:a1'), $this->thingOf($this->ours, 'product', $this->other, 'p:b1'));
    }

    public function test_a_no_is_said_of_two_things_whichever_of_their_keys_was_asked_about(): void
    {
        $this->offers($this->shop, 'a1', ['sku' => 'AAA-1', 'name' => 'Rose night cream']);
        $books = $this->booksOf($this->ours);
        $this->article($books, 'Rose night creme', 'BBB-2');
        $this->offers($this->other, 'b1', ['sku' => 'BBB-2', 'name' => 'Rose night creme']);
        $this->look($this->ours, 'product');
        $question = $this->questions($this->ours)->sole();
        $no = $this->things()->reject($question, $this->decides($question->fabric_entity_id));
        $this->assertSame(0, $this->look($this->ours, 'product')->asked);
        $refused = $this->questions($this->ours, FabricEntityLink::REJECTED);
        $this->assertGreaterThan(0, $refused->count());

        // يُرجَع عنه فيصير سؤالاً واحداً كما كان
        $this->things()->undo($no, $this->decides($no->fabric_entity_id));
        $this->look($this->ours, 'product');
        $this->assertCount(0, $this->questions($this->ours, FabricEntityLink::REJECTED));
        $this->assertSame([$question->origin, $question->key], array_values($this->questions($this->ours)->sole()->only(['origin', 'key'])));
    }

    /** الترتيبُ لا يغيّر ما يُربط: أيُّهم دخل أوّلاً */
    public function test_whatever_came_first_the_same_things_are_one(): void
    {
        $rows = [[$this->shop, 'a', ['sku' => 'S-10', 'name' => 'Rose cream']], [$this->other, 'b', ['sku' => 'S-10', 'barcode' => self::BAR_CODE, 'name' => 'Oak table']], [$this->third, 'c', ['barcode' => self::BAR_CODE, 'name' => 'Green tea']], [$this->fourth, 'd', ['sku' => 'S-99', 'name' => 'Lemon soap']]];
        $groups = [];
        foreach ([[0, 1, 2, 3], [2, 1, 0, 3], [1, 3, 2, 0]] as $order) {
            DB::beginTransaction();
            foreach ($order as $at) {
                $this->offers(...$rows[$at]);
                $this->look($this->ours, 'product');
            }
            $by = [];
            foreach ($this->hanging($this->ours, 'product') as $ref => $thing) $by[$thing][] = $ref;
            sort($by);
            $groups[] = $by;
            DB::rollBack();
        }
        $this->assertSame([$groups[0], $groups[0]], [$groups[1], $groups[2]]);
        $this->assertCount(3, $groups[0][0]);
    }
}
