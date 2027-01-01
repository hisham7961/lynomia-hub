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

    /** الضريبةُ بنوعها ونسبتها (B-020)، وما حُسبت عليه على سطر الدفتر. وما لم يقله أودو null */
    public function test_تصل_الضرائبُ_بنوعها_ونسبتها_وما_حُسبت_عليه(): void
    {
        $this->odooExtra['account.move.line'] = ['tax_line_id', 'tax_group_id', 'tax_base_amount', 'tax_repartition_line_id'];
        $c = $this->odooHost(self::A);
        $tax = fn (int $id, string $shape, mixed $amount, array $x = []) => $this->odooPut(self::A, 'account.tax', $id, $x + ['name' => 'ض' . $id, 'company_id' => [1, 'x'], 'amount_type' => $shape, 'amount' => $amount, 'type_tax_use' => 'sale', 'tax_group_id' => [9, 'أساسية'], 'price_include' => false, 'active' => true]);
        $tax(3, 'percent', 5.0);
        $tax(4, 'group', 0.0, ['active' => false, 'tax_group_id' => false]);
        $this->odooAccount(self::A, 70, '2300', 'liability_current');
        $this->odooEntry(self::A, 5, '2026-03-02', [51 => [70, '0', '5', ['tax_line_id' => [3, 'ض3'], 'tax_base_amount' => 100.0, 'tax_repartition_line_id' => [8, 'x']]], 52 => [70, '5', '0', ['tax_base_amount' => 0.0]]]);
        $this->openOdoo($c, areas: ['sources.odoo_books']);
        $this->assertSame('done', MirrorSync::run($c->fresh(), 30)['status']);
        $this->assertSame([[3, 'ض3', 'sale', 'percent', '5.0000', 0, 9, 1], [4, 'ض4', 'sale', 'group', '0.0000', 0, null, 0]], DB::table('odoo_taxes')->orderBy('odoo_id')->get()
            ->map(fn ($r) => [(int) $r->odoo_id, $r->name, $r->side, $r->shape, number_format((float) $r->rate, 4, '.', ''), (int) $r->included, $r->group_odoo_id === null ? null : (int) $r->group_odoo_id, (int) $r->active])->all());
        $this->assertSame([[100.0, 8], [null, null]], DB::table('odoo_ledger_lines')->orderBy('odoo_id')->get()->map(fn ($r) => [$r->tax_base === null ? null : (float) $r->tax_base, $r->tax_share_odoo_id === null ? null : (int) $r->tax_share_odoo_id])->all());

        $this->odooLacks[self::A . '|account.tax'] = ['amount', 'price_include'];
        $this->travel(25)->hours();
        $this->assertSame('done', MirrorSync::run($c->fresh(), 30)['status']);
        $this->assertNull(DB::table('odoo_taxes')->where('odoo_id', 3)->value('rate'));
        $this->assertNull(DB::table('odoo_taxes')->where('odoo_id', 3)->value('included'));
    }
}
