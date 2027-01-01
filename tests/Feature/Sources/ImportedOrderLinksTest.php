<?php

namespace Tests\Feature\Sources;

use App\Models\Mirror\OdooSyncCursor;
use App\Support\Sources\Odoo\MirrorSync;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FakesOdooServer;
use Tests\TestCase;

/** الأمرُ وراء الفاتورة (E-051): يُقرأ كما ربطه أودو، وما لا يقوله الخادمُ يُقال إنه لم يقله، لا «بلا أمر» */
class ImportedOrderLinksTest extends TestCase
{
    use FakesOdooServer;

    private const A = 'a.example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 12:00:00');
        $this->bootOdooServer();
        $this->odooExtra = ['account.move.line' => ['sale_line_ids', 'purchase_line_id']];
    }

    private function story(): \App\Models\OdooConnection
    {
        $c = $this->odooHost(self::A);
        $this->odooOrder(self::A, 1, '2026-03-01 10:00:00', '30');
        $this->odooLine(self::A, 11, 1, '30');
        $this->odooInvoice(self::A, 50, 'out_invoice', '2026-03-02', '30');
        foreach ([500 => [11], 502 => [12, 11], 503 => []] as $id => $of) $this->odooPut(self::A, 'account.move.line', $id, ['id' => $id, 'sale_line_ids' => $of] + $this->odoo[self::A]['account.move.line'][500]);
        $this->odooAccount(self::A, 70, '2100', 'liability_payable');
        $this->odooEntry(self::A, 60, '2026-03-03', [601 => [70, '5', '0', ['purchase_line_id' => [31, 'x']]], 602 => [70, '0', '5', ['purchase_line_id' => false]]], ['move_type' => 'in_invoice']);
        $this->openOdoo($c, areas: ['sources.odoo_books']);

        return $c;
    }

    private function links(): array
    {
        return [DB::table('odoo_invoice_lines')->orderBy('odoo_id')->get(['sale_line_odoo_ids', 'sale_line_odoo_id'])->map(fn ($r) => [$r->sale_line_odoo_ids, $r->sale_line_odoo_id === null ? null : (int) $r->sale_line_odoo_id])->all(),
            DB::table('odoo_ledger_lines')->where('move_odoo_id', 60)->orderBy('odoo_id')->pluck('purchase_line_odoo_id')->map(fn ($v) => $v === null ? null : (int) $v)->all()];
    }

    private function lacks(): array
    {
        return OdooSyncCursor::query()->whereIn('entity', ['invoice_lines', 'ledger@1'])->orderBy('entity')->pluck('lacks', 'entity')->all();
    }

    public function test_يصل_سطرُ_الأمر_كما_ربطه_أودو(): void
    {
        $c = $this->story();
        $this->assertSame('done', MirrorSync::run($c->fresh(), 30)['status']);
        $this->assertSame([[['11', 11], ['11,12', null], ['', null]], [31, null]], $this->links());
        $this->assertSame(['invoice_lines' => null, 'ledger@1' => null], $this->lacks());
        foreach ($this->odooCalls as $call) $this->assertContains($call['method'], \App\Support\Sources\Odoo\MethodAllowlist::READ_ONLY);
    }

    public function test_وخادمٌ_بلا_التطبيق_أو_بلا_الحقّ_يُقال_عنه_ثم_يُعاد_حين_يظهر(): void
    {
        $this->odooLacks[self::A . '|account.move.line'] = ['sale_line_ids', 'purchase_line_id'];
        $c = $this->story();
        $this->assertSame('done', MirrorSync::run($c->fresh(), 30)['status']);
        $this->assertSame([[[null, null], [null, null], [null, null]], [null, null]], $this->links());
        $this->assertSame(['invoice_lines' => 'sale_line_ids', 'ledger@1' => 'purchase_line_id'], $this->lacks());

        // ثُبّت التطبيق: ما استُورد بلا ربطٍ يُقرأ من أوّله مرّةً واحدة، بلا أن يتبدّل السجلُّ في أودو
        $this->odooLacks = [];
        $this->travel(25)->hours();
        MirrorSync::run($c->fresh(), 30);
        $this->assertSame([[['11', 11], ['11,12', null], ['', null]], [31, null]], $this->links());
        $this->assertSame(['invoice_lines' => null, 'ledger@1' => null], $this->lacks());
        $this->odooCalls = [];
        $this->travel(1)->hours();
        MirrorSync::run($c->fresh(), 30);
        $asked = array_filter($this->odooCalls, fn ($x) => $x['model'] === 'account.move.line' && $x['method'] === 'search_read' && in_array('sale_line_ids', $x['kw']['fields'] ?? [], true) && ! str_contains(json_encode($x['args']), 'write_date'));
        $this->assertSame([], $asked, 'أُعيدت القراءةُ من أوّلها مرّةً ثانية');
    }

    /** إعادةُ القراءة لحقلٍ جديد لا تجعل ما قُرئ مجهولاً: نسخةُ آخرِ قراءةٍ اكتملت محفوظة */
    public function test_ونسخةُ_ما_اكتمل_لا_تُنسى_أثناء_الإعادة(): void
    {
        $c = $this->story();
        MirrorSync::run($c->fresh(), 30);
        $at = fn () => OdooSyncCursor::query()->where('entity', 'ledger@1')->sole();
        $this->assertSame(\App\Support\Sources\Odoo\ReadModels::version('ledger'), (int) $at()->complete_version);
        $at()->forceFill(['transform_version' => 2, 'complete_version' => null])->save();
        $this->odooBefore = function (array $call) { if ($call['model'] === 'account.move.line' && $call['method'] === 'search_read' && in_array('account_id', $call['kw']['fields'] ?? [], true)) throw new \RuntimeException('انقطاع'); };
        MirrorSync::run($c->fresh(), 30);
        $this->assertSame([3, 2, true, false], [(int) $at()->transform_version, (int) $at()->complete_version, $at()->readAt(2), $at()->readAt(3)]);
        $this->odooBefore = null;
        $this->travel(1)->hours();
        MirrorSync::run($c->fresh(), 30);
        $this->assertTrue($at()->readAt(3));
    }
}
