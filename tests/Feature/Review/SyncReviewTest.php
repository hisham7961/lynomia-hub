<?php

namespace Tests\Feature\Review;

use App\Models\Mirror\OdooSalesOrder;
use App\Models\Mirror\OdooSalesOrderLine;
use App\Support\Metrics\SalesMetrics;
use App\Support\Metrics\SalesQuestion;
use App\Support\Sources\Odoo\MirrorSync;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

class SyncReviewTest extends TestCase
{
    use FakesOdooServer;

    private const A = 'a.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
    }

    /** Read user narrowed to 3 of 45 orders: 42 orders vanish silently (floor is 50 whatever the size of the account). */
    public function test_a_small_account_is_protected_from_a_mass_disappearance_too(): void
    {
        $a = $this->odooHost(self::A);
        for ($i = 1; $i <= 45; $i++) $this->odooOrder(self::A, $i, '2026-03-01 10:00:00', '1');
        $this->openOdoo($a);
        MirrorSync::run($a, 60);
        $this->odoo[self::A]['sale.order'] = array_slice($this->odoo[self::A]['sale.order'], 0, 3, true);
        $this->travel(21)->hours();
        $r = MirrorSync::run($a, 60);
        $this->assertSame([45, 'failed'], [OdooSalesOrder::whereNull('removed_at')->count(), $r['entities']['orders#ids']['status']]);
    }

    /** A line deleted in Odoo (the order's own total is re-read at once) stays in the figure until the next daily sweep. */
    public function test_a_line_deleted_in_odoo_leaves_the_figure_when_its_order_is_reread(): void
    {
        $a = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '100');
        $this->odooLine(self::A, 20, 1, '40');
        $this->odooLine(self::A, 21, 1, '60');
        $hub = $this->openOdoo($a);
        MirrorSync::run($a, 30);
        unset($this->odoo[self::A]['sale.order.line'][21]);
        $this->travel(1)->hours();
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '40', [], '2026-03-10 09:30:00');
        MirrorSync::run($a, 30);
        $this->assertSame(40.0, (float) OdooSalesOrder::sole()->amount_untaxed);
        $n = SalesMetrics::compareForCompany($hub->id, new SalesQuestion('sales.confirmed', $hub->id, '2026-03-01', '2026-03-05'));
        $this->assertSame('40.000', $n->current, 'state=' . $n->state . ' notes=' . json_encode($n->notes, JSON_UNESCAPED_UNICODE));
    }

    /** Partner write that is rejected must not spin until the deadline every run. (sanity: many partners) */
    public function test_partial_company_visibility_returns_all_history(): void
    {
        $a = $this->odooHost(self::A, [1 => ['x', 'KWD'], 2 => ['y', 'KWD']]);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '5');
        $this->odooLine(self::A, 20, 1, '5');
        $hub = $this->openOdoo($a);
        MirrorSync::run($a, 30);
        $co = $this->odoo[self::A]['res.company'][1];
        unset($this->odoo[self::A]['res.company'][1]);
        $this->travel(1)->hours();
        MirrorSync::run($a, 30);
        $this->odoo[self::A]['res.company'][1] = $co;
        $this->travel(1)->hours();
        $r = MirrorSync::run($a, 30);
        if ($r['status'] === 'off') $r = tap(MirrorSync::discover($a), fn () => MirrorSync::run($a, 30));
        $n = SalesMetrics::compareForCompany($hub->id, new SalesQuestion('sales.confirmed', $hub->id, '2026-03-01', '2026-03-05'));
        $this->assertSame('5.000', $n->current, json_encode([$r, $n->state]));
        $this->assertSame(1, OdooSalesOrderLine::count());
    }
}
