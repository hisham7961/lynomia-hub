<?php

namespace Tests\Feature\Review2;

use App\Models\Setting;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** وحداتُ القياس والكميّاتُ من خادم أودو إلى الشاشة: الرصيدُ حبّةٌ دائماً، والبيعُ والشراءُ بوحدة البند */
class CommerceUnitsReviewTest extends TestCase
{
    use FakesOdooServer;

    private const H = 'a.example.com';

    private \App\Models\Company $hub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '5']);
        Setting::updateOrCreate(['key' => 'commerce.safety_days'], ['value' => '0']);
        Cache::forget('settings:all');
        $this->odooExtra = ['sale.order.line' => ['product_uom_id'], 'purchase.order.line' => ['product_uom_id', 'product_uom_qty'], 'product.product' => ['uom_id']];

        $a = $this->odooHost(self::H);
        $this->odooPut(self::H, 'product.product', 40, ['name' => 'صنف أربعون', 'default_code' => 'P40', 'categ_id' => false, 'active' => true, 'uom_id' => [1, 'Units']]);
        $this->odooOrder(self::H, 1, '2025-10-01 10:00:00', '9');
        $this->odooLine(self::H, 10, 1, '9', ['product_uom_qty' => 9.0, 'product_uom_id' => [2, 'Dozens']]);
        $this->odooOrder(self::H, 2, '2026-02-10 10:00:00', '90');
        $this->odooLine(self::H, 20, 2, '90', ['product_uom_qty' => 90.0, 'product_uom_id' => [2, 'Dozens']]);   // ١٠٨٠ حبّة في ٩٠ يوماً = ١٢ كلَّ يوم
        $this->odooQuant(self::H, 1, 40, '24');                                                                    // ٢٤ حبّة = يومان
        $this->hub = $this->openOdoo($a, areas: ['sources.odoo_supply']);
        $this->assertSame('done', MirrorSync::run($a, 30)['status']);
    }

    public function test_بيعٌ_بالدزينة_ورصيدٌ_بالحبّة_لا_يُعطى_حكماً_واثقاً(): void
    {
        $r = array_values(StockBook::forCompany($this->hub->id)->rows())[0];
        $this->assertNotSame(['ok', '1', 24], [$r['state'], $r['rate'], $r['cover']], 'يكفي يومين والمهلةُ خمسة، والشاشةُ تقول «يكفي ٢٤ يوماً» ولا تنبيه');
    }

    public function test_صفحةُ_الصنف_تقول_إن_الوحدات_لا_تُحوَّل(): void
    {
        $key = array_key_first(StockBook::forCompany($this->hub->id)->rows());
        $html = $this->actingAs($this->owner)->get(route('companystock.item', ['company' => $this->hub->id, 'item' => $key]))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/وحد(ة|ات)\s+(القياس|كلِّ)/u', html_entity_decode((string) $html)), 'الاقتراحُ والتغطيةُ معروضان بلا كلمةٍ عن الوحدة');
    }

    public function test_نفد_كلُّ_ما_في_المستودع_فلا_يبقى_رصيدُ_الأمس(): void
    {
        // أودو يحذف صفَّ الكميّة حين يبلغ الصفر: لم يبقَ صفٌّ، ورصيدُ الصنف صفر
        $this->odoo[self::H]['stock.quant'] = [];
        $this->travel(65)->minutes();
        MirrorSync::run(\App\Models\OdooConnection::sole(), 30);
        $b = StockBook::forCompany($this->hub->id);
        $r = array_values($b->rows())[0];
        $this->assertTrue($r['on_hand'] === '0' || ! $b->isWhole() || $b->stock->notes !== [], "الرصيدُ في أودو صفرٌ، والشاشةُ تعرض {$r['on_hand']} بلا إعلانٍ أن المطابقةَ رُفضت");
    }
}
