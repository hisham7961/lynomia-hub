<?php

namespace Tests\Feature\Sources;

use App\Models\Mirror\OdooSyncCursor;
use App\Support\Sources\Odoo\MirrorSync;
use App\Support\Sources\Odoo\ReadModels;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** ما يصل من أودو لهامش الأمر (التكلفةُ على البند) وللضريبة المسجَّلة (الضريبةُ ومجموعتُها على السطر) */
class ImportedCostAndTaxTest extends TestCase
{
    use FakesOdooServer;

    private const A = 'a.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
        $this->odooExtra = ['sale.order.line' => ['purchase_price'], 'account.move.line' => ['tax_line_id', 'tax_group_id']];
    }

    public function test_تصل_التكلفةُ_والضريبةُ_كما_كُتبتا_وما_غاب_مجهول(): void
    {
        $c = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '30');
        $this->odooLine(self::A, 11, 1, '20', ['purchase_price' => 7.125]);
        $this->odooLine(self::A, 12, 1, '10', ['purchase_price' => false]);
        $this->odooAccount(self::A, 70, '2300', 'liability_current');
        $this->odooEntry(self::A, 5, '2026-03-02', [51 => [70, '0', '5', ['tax_line_id' => [3, 'ضريبة 5%'], 'tax_group_id' => [9, 'أساسية']]], 52 => [70, '5', '0', ['tax_line_id' => false, 'tax_group_id' => false]]]);
        $this->openOdoo($c, areas: ['sources.odoo_books']);
        $this->assertSame('done', MirrorSync::run($c->fresh(), 30)['status']);

        $cost = DB::table('odoo_sales_order_lines')->orderBy('odoo_id')->pluck('unit_cost', 'odoo_id')->all();
        $this->assertSame(0, \Brick\Math\BigDecimal::of((string) $cost[11])->compareTo('7.125'));
        $this->assertNull($cost[12]);
        $tax = DB::table('odoo_ledger_lines')->orderBy('odoo_id')->get(['tax_odoo_id', 'tax_name', 'tax_group_odoo_id', 'tax_group_name'])->map(fn ($r) => array_values((array) $r))->all();
        $this->assertEquals([[3, 'ضريبة 5%', 9, 'أساسية'], [null, null, null, null]], $tax);
    }

    /** دفترٌ استُورد قبل هذه الأعمدة يُقرأ من أوّله مرّةً واحدة */
    public function test_والدفترُ_القديم_يُعاد_قراءتُه_مرّة(): void
    {
        $c = $this->odooHost(self::A);
        $this->odooAccount(self::A, 70, '2300', 'liability_current');
        $this->odooEntry(self::A, 5, '2026-03-02', [51 => [70, '0', '5', ['tax_line_id' => [3, 'ضريبة'], 'tax_group_id' => [9, 'أساسية']]], 52 => [70, '5', '0']]);
        $this->openOdoo($c, areas: ['sources.odoo_books']);
        MirrorSync::run($c->fresh(), 30);
        DB::table('odoo_ledger_lines')->update(['tax_odoo_id' => null, 'tax_name' => null]);
        OdooSyncCursor::query()->where('entity', 'like', 'ledger%')->update(['transform_version' => 1]);

        MirrorSync::run($c->fresh(), 30);
        $this->assertSame(1, DB::table('odoo_ledger_lines')->where('tax_name', 'ضريبة')->count());
        $this->assertSame([ReadModels::version('ledger')], OdooSyncCursor::query()->where('entity', 'ledger@1')->pluck('transform_version')->map('intval')->unique()->values()->all());
    }
}
