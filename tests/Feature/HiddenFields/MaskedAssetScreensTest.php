<?php

namespace Tests\Feature\HiddenFields;

use App\Models\Asset;
use App\Models\AssetCustody;
use App\Models\Company;
use App\Models\EndpointDevice;
use App\Models\InventorySession;
use App\Models\PhoneNumber;
use App\Models\Product;
use App\Models\Project;
use App\Models\Quote;
use App\Models\Station;
use App\Models\StockItem;
use App\Models\StockMove;
use App\Support\Assets\AssetLife;
use App\Support\Assets\Custody;
use App\Support\Platform\Modules\FieldMask;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\HiddenFields\MasksReader;
use Tests\TestCase;

/** كتالوجُ العهد والماسحُ والجردُ والأجهزةُ والمحطات والمخزون: المحجوبُ من بيانات الأصل يُقال إنّه محجوب */
class MaskedAssetScreensTest extends TestCase
{
    use MasksReader;

    private Asset $asset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->asset = Asset::create(['name' => 'جهاز الأصل', 'type' => 'لابتوب', 'status' => 'قيد الاستخدام', 'serial' => 'SER-HID-771', 'price' => 648231, 'holder_id' => $this->employee->id,
            'loc' => 'موقع مكتوم', 'buy_date' => '2024-02-03', 'warranty' => now()->addDays(20)->toDateString(), 'vendor' => 'مورد مكتوم']);
    }

    public function test_the_custody_catalogue_masks_holder_price_and_the_card_facts(): void
    {
        $holder = $this->employee->name;
        $u = $this->reader(['assets' => ['holderId', 'price', 'serial', 'loc', 'status', 'warranty', 'buyDate', 'vendor']]);
        $cat = Custody::catCode('لابتوب');
        $gone = [$holder, '648,231', 'SER-HID-771', 'موقع مكتوم', 'مورد مكتوم', '2024-02-03'];
        // قوائمُ اختيار الموظف تسمّي كلَّ أحد، فلا تقول من الحائز
        $seen = fn (string $url) => (string) preg_replace('~<select\b.*?</select>~s', '', $this->seenBy($u, $url));
        $this->assertShows($seen('/custody'), [...$gone, '0 بيد موظف'], ['الحائزون محجوبون عن دورك'], 'الكتالوج:');
        $this->assertShows($seen("/custody/cat/$cat"), [...$gone, 'في المخزن'], ['الحائز محجوب', 'جهاز الأصل'], 'الصنف:');
        $this->assertShows($this->seenBy($u, "/custody/{$this->asset->id}/spec"), [...$gone, 'المخزن (بلا حائز)', 'قيد الاستخدام'], [$this->asset->code, FieldMask::TEXT], 'البطاقة:');
        $this->assertShows($this->seenBy($this->owner, "/custody/{$this->asset->id}/spec"), ['محجوب'], [$holder, 'SER-HID-771', 'موقع مكتوم', 'مورد مكتوم', '2024-02-03']);

        $permit = AssetCustody::create(['asset_id' => $this->asset->id, 'user_id' => $this->employee->id, 'action' => Custody::PERMITS[0], 'at' => now()->toDateString(), 'permit_no' => 'P-1', 'status' => 'ساري']);
        $this->assertShows($this->seenBy($u, "/custody/{$this->asset->id}/permit/{$permit->id}"), ['SER-HID-771', 'موقع مكتوم'], ['P-1', FieldMask::TEXT], 'التصريح:');
    }

    public function test_a_page_or_label_built_on_a_hidden_code_says_so_instead_of_opening(): void
    {
        $cat = Custody::catCode('لابتوب');
        $this->actingAs($this->reader(['assets' => ['type']]))->get("/custody/cat/$cat")->assertForbidden()->assertSee('محجوب عن دورك');
        $u = $this->reader(['assets' => ['code'], 'products' => ['code']]);
        $this->assertShows($this->seenBy($u, '/custody'), [$this->asset->code]);
        $this->actingAs($u)->get("/custody/{$this->asset->id}/label")->assertForbidden();
        $this->actingAs($u)->get('/identity/labels?all=1')->assertForbidden();
        $this->actingAs($u)->get('/identity/product/' . Product::create(['name' => 'طراز'])->id . '/label')->assertForbidden();
    }

    public function test_the_asset_life_page_writes_masked_where_it_used_to_write_zero(): void
    {
        DB::table('asset_maintenance')->insert(['id' => (string) Str::uuid(), 'asset_id' => $this->asset->id, 'title' => 'إصلاح', 'kind' => 'إصلاح عطل', 'date' => now()->toDateString(), 'cost' => 590777, 'status' => 'مكتملة', 'created_at' => now(), 'updated_at' => now()]);
        $this->assertShows($this->seenBy($this->owner, '/assets-life'), ['محجوب'], ['648,231', '590,777']);
        $u = $this->reader(['assets' => ['price', 'holderId', 'warranty', 'status']]);
        $html = $this->seenBy($u, '/assets-life');
        $this->assertShows($html, ['648,231', $this->employee->name, 'ضمانٌ ينتهي قريباً', '91٪'], ['محجوب عن دورك', 'لا يشمل المحجوبَ عن دورك: الضمان']);
        $this->actingAs($u);
        $sum = AssetLife::summary();
        $this->assertSame([null, null, null], [$sum['value'], $sum['held'], $sum['inMaint']]);
        // والصيانةُ وحدةٌ لها صلاحيتُها
        $this->assertShows($this->seenBy($this->reader([], [], ['matrix' => ['assetlog' => ['v' => 0]]]), '/assets-life'), ['590,777', 'صيانة ١٢ شهراً'], ['648,231']);
    }

    public function test_the_scanner_does_not_answer_what_the_field_hides(): void
    {
        $u = $this->reader(['assets' => ['holderId', 'status', 'loc', 'type']]);
        $hit = $this->actingAs($u)->getJson('/identity/resolve?q=' . $this->asset->code)->assertOk();
        $this->assertShows((string) $hit->getContent(), [$this->employee->name, 'موقع مكتوم', 'قيد الاستخدام'], [$this->asset->code]);
        $blind = $this->reader(['assets' => ['code', 'serial', 'barcode', 'tag']]);
        $api = $this->getJson('/api/v1/identity/resolve/' . $this->asset->code, ['Authorization' => 'Bearer ' . $this->apiToken($blind)]);
        $this->assertStringNotContainsString($this->asset->code, (string) json_encode($api->json('code')));

        // خطُّ اتصالٍ ليس من أنواع العقد: يُجاب «لا شيء» ولا يسقط
        auth()->forgetGuards();
        PhoneNumber::create(['name' => 'خط', 'number' => '96555512377', 'iccid' => '8996500000000000001']);
        $this->getJson('/api/v1/identity/resolve/8996500000000000001', ['Authorization' => 'Bearer ' . $this->apiToken($this->reader())])->assertOk()->assertJsonPath('type', 'none');
    }

    public function test_an_inventory_snapshot_is_read_with_todays_mask(): void
    {
        $this->actingAs($this->owner)->post(route('inventory.freeze'))->assertRedirect();
        $s = InventorySession::firstOrFail();
        $this->assertShows($this->seenBy($this->owner, "/inventory/{$s->id}"), [], [$this->asset->code, 'لابتوب']);
        $this->assertShows($this->seenBy($this->reader(['assets' => ['code', 'type']]), "/inventory/{$s->id}"), [$this->asset->code, 'لابتوب'], ['جهاز الأصل']);
    }

    public function test_endpoint_and_station_screens_mask_the_device_and_its_holder(): void
    {
        $d = EndpointDevice::create(['company_id' => Company::create(['name_ar' => 'ش'])->id, 'asset_id' => $this->asset->id, 'device_uuid' => 'UUID-HID-9', 'os' => 'windows', 'status' => 'locked', 'last_heartbeat_at' => '2026-01-02 03:04:00']);
        $u = $this->reader(['endpoints' => ['status', 'lastHeartbeatAt', 'os', 'deviceUuid']], ['secOps', 'monitor']);
        $this->assertShows($this->seenBy($u, '/endpoints'), ['2026-01-02', 'مقفل'], ['الحالة محجوبة', 'النبضة محجوبة']);
        $this->assertShows($this->seenBy($u, "/endpoints/{$d->id}"), ['2026-01-02', 'UUID-HID-9', 'Windows'], ['الحالة محجوب عن دورك', 'النظام محجوب عن دورك']);

        $st = Station::create(['name' => 'محطة', 'status' => 'مشغولة', 'loc' => 'طابق مكتوم']);
        $this->asset->update(['station_id' => $st->id]);
        $this->assertShows($this->seenBy($this->reader(['assets' => ['stationId']]), "/m/stations/{$st->id}"), ['جهاز الأصل'], ['محجوب']);
        $this->assertShows($this->seenBy($this->owner, "/m/stations/{$st->id}"), [], ['جهاز الأصل']);
    }

    public function test_a_refused_stock_posting_does_not_print_the_hidden_balance(): void
    {
        $item = StockItem::create(['name' => 'صنف', 'qty' => 0]);
        DB::table('stock_items')->where('id', $item->id)->update(['qty' => 37]);
        $mv = StockMove::create(['item_id' => $item->id, 'kind' => 'صرف', 'date' => now()->toDateString(), 'qty' => 90, 'status' => 'مسودة']);
        $post = fn ($u) => $this->actingAs($u)->post(route('stockmv.act', $mv->id), ['do' => 'confirm']);
        $this->assertStringContainsString('37', (string) $post($this->owner)->assertStatus(422)->getContent());
        $no = $post($this->reader(['stock' => ['qty']]))->assertStatus(422);
        $this->assertShows(self::withoutOpaqueIds((string) $no->getContent()), ['المتاح 37'], ['وكميّتُه محجوبة عن دورك']);
    }

    public function test_carton_counts_on_a_quote_come_from_the_stock_field(): void
    {
        StockItem::create(['name' => 'كيس أسمنت', 'qty' => 0, 'carton_qty' => 10]);
        $q = Quote::create(['doc_no' => 'Q-CTN-1', 'title' => 'عرض', 'items' => 'كيس أسمنت | 35 | 2', 'total' => 70, 'currency' => 'د.ك']);
        $this->assertShows($this->seenBy($this->owner, "/quote/{$q->id}/doc"), [], ['كرتون']);
        $this->assertShows($this->seenBy($this->reader(['stock' => ['cartonQty']]), "/quote/{$q->id}/doc"), ['كرتون']);
    }

    public function test_the_assets_of_a_project_are_listed_without_what_is_hidden(): void
    {
        $p = Project::create(['name' => 'مشروع', 'status' => 'قيد التنفيذ']);
        app(\App\Support\Assets\AssetProjectService::class)->assign($this->asset, $p, $this->owner);
        $this->assertShows($this->seenBy($this->owner, "/m/projects/{$p->id}"), [], [$this->asset->code]);
        $u = $this->reader(['assets' => ['code', 'status', 'type']]);
        $this->assertShows($this->seenBy($u, "/m/projects/{$p->id}"), [$this->asset->code], ['الكود محجوب', 'النوع محجوب', 'الحالة محجوبة']);
        auth()->forgetGuards();
        $row = $this->getJson("/api/v1/projects/{$p->id}/assets", ['Authorization' => 'Bearer ' . $this->apiToken($u)])->assertOk();
        $this->assertShows((string) $row->getContent(), [$this->asset->code]);
    }
}
