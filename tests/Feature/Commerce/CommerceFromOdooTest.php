<?php

namespace Tests\Feature\Commerce;

use App\Models\Setting;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Commerce\Subscriptions;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** من خادم أودو (في الذاكرة) إلى الرقم: ما يكتبه الاستيرادُ الحقيقيّ هو ما يقرؤه الحساب، لا ما تصنعه الاختبارات */
class CommerceFromOdooTest extends TestCase
{
    use FakesOdooServer;

    private const H = 'a.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
    }

    public function test_المستوردُ_يصل_إلى_الكميّات_والاشتراكات(): void
    {
        $a = $this->odooHost(self::H);
        $this->odooOrder(self::H, 1, '2025-10-01 10:00:00', '9');
        $this->odooLine(self::H, 10, 1, '9', ['product_uom_qty' => 9.0]);
        $this->odooOrder(self::H, 2, '2026-02-10 10:00:00', '90', ['is_subscription' => true, 'subscription_state' => '3_progress', 'recurring_monthly' => 7.5, 'start_date' => '2026-02-15', 'end_date' => '2026-03-20', 'next_invoice_date' => '2026-03-15']);
        $this->odooLine(self::H, 20, 2, '90', ['product_uom_qty' => 90.0]);
        $this->odooQuant(self::H, 1, 40, '12', ['reserved_quantity' => 2.0]);
        $this->odooPurchase(self::H, 5, '2026-03-01 08:00:00', '10');
        $hub = $this->openOdoo($a, areas: ['sources.odoo_supply']);
        $this->assertSame('done', MirrorSync::run($a, 30)['status']);

        $b = StockBook::forCompany($hub->id);
        $this->assertSame(['ok', 'ok', 'ok', true], [$b->stock->state, $b->sales->state, $b->purchases->state, $b->isWhole()]);
        $r = array_values($b->rows());
        $this->assertCount(1, $r);
        $this->assertSame(['12', '2', '10', '1', 10], [$r[0]['on_hand'], $r[0]['reserved'], $r[0]['free'], $r[0]['rate'], $r[0]['cover']]);
        $s = Subscriptions::forReader($this->owner, $hub->id)->summary();
        $this->assertSame(['ok', '7.500', 1, 1, 1], [$s['state'], $s['monthly'], $s['counts']['active'], $s['counts']['renewing'], $s['counts']['started']]);
    }

    public function test_قاعدةٌ_بلا_مخزونٍ_ولا_اشتراكاتٍ_تقول_ذلك(): void
    {
        $a = $this->odooHost(self::H);
        $this->odooOrder(self::H, 1, '2026-02-10 10:00:00', '9');
        $this->odooLine(self::H, 10, 1, '9');
        foreach (['stock.quant', 'purchase.order', 'purchase.order.line'] as $m) unset($this->odoo[self::H][$m]);
        $this->odooLacks[self::H . '|sale.order'] = ['is_subscription', 'subscription_state', 'recurring_monthly', 'start_date', 'end_date', 'next_invoice_date'];
        $hub = $this->openOdoo($a, areas: ['sources.odoo_supply']);
        MirrorSync::run($a, 30);

        $b = StockBook::forCompany($hub->id);
        $this->assertSame(['not_installed', 'not_installed', []], [$b->stock->state, $b->purchases->state, $b->rows()]);
        $this->assertStringContainsString('غيرُ مثبّتٍ في المصدر', (string) $b->stock->reason);
        $s = Subscriptions::forReader($this->owner, $hub->id)->summary();
        $this->assertSame(['none', null], [$s['state'], $s['monthly']]);
        $this->assertStringContainsString('غيرُ مثبّتٍ في المصدر', $s['reason']);
    }
}
