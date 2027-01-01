<?php

namespace Tests\Feature\Review43;

use App\Support\Insights\Strategy\Flow\OrderFlows;
use App\Support\Insights\Strategy\SectionAccess;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** مراجعة ٤٣، E-051 */
class OrderFlowsAttackTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->travelTo('2026-06-21 12:00:00');
        $this->synced($this->src, '2026-06-21 06:00:00');
        $this->booksOn($this->co, $this->src, '2026-06-21 06:00:00');
        $this->supplied($this->src, '2026-06-21 06:00:00');
        DB::table('odoo_sync_cursors')->where('entity', 'invoice_lines')->update(['transform_version' => 2, 'complete_version' => 2]);
        foreach ([[12, '1200', 'asset_receivable'], [21, '2100', 'liability_payable'], [1, '1000', 'asset_cash']] as [$i, $c, $k]) $this->account($i, $c, $c, $k);
        CompanyFeatures::set($this->owner, SectionAccess::VALUE, $this->co->id, true, 'تجربة');
    }

    private function line(string $order): int
    {
        return (int) DB::table('odoo_sales_order_lines')->where('order_id', $order)->value('odoo_id');
    }

    /** @return array{0: int, 1: int} القيدُ وسطرُ ذمّته */
    private function bill(string $day, string $amount, int $line, array $x = []): array
    {
        $inv = $this->invoice($day, $amount, [[40, $amount, ['sale_line_odoo_ids' => (string) $line, 'sale_line_odoo_id' => $line]]], $x);
        $move = (int) DB::table('odoo_invoices')->where('id', $inv)->value('odoo_id');

        return [$move, $this->entry($day, [[12, $amount, '0']], ['move_odoo_id' => $move, 'move_type' => 'out_invoice'])[0]];
    }

    private function pay(int $line, string $day, string $amount, string $type = 'entry'): void
    {
        $this->reconcile($line, $this->entry($day, [[12, '0', $amount]], ['move_type' => $type])[0], $amount, $day);
    }

    private function sale(): array
    {
        Cache::flush();
        $u = $this->reader([$this->co->id], self::booksMatrix() + ['purchases' => ['v' => 1]]);

        return array_column(OrderFlows::of($u, $this->co->id), null, 'key')['sale'];
    }

    /**
     * أمرٌ بـ100: فُوتر 60 في 11 مارس و50 في 21 مارس (أكثرَ مما طُلب). الأولى: إشعارٌ دائنٌ 20 ثم 40 نقداً في 31 مارس. الثانية: 30 من 50.
     * وأمرٌ بالدولار فُوتر بدنانيره. وأمرٌ أُلغي وله فاتورة. فالخطوةُ الأولى: 10 و5 أيّام، والثانية: 20 يوماً، واثنتان تنتظران.
     */
    public function test_partial_over_returned_cancelled_and_another_currency(): void
    {
        $a = $this->line($this->order('2026-03-01', [[40, '100']]));
        [, $one] = $this->bill('2026-03-11', '60', $a);
        [, $two] = $this->bill('2026-03-21', '50', $a);
        $this->pay($one, '2026-03-15', '20', 'out_refund');
        $this->pay($one, '2026-03-31', '40');
        $this->pay($two, '2026-04-10', '30');
        $this->bill('2026-04-06', '30.5', $this->line($this->order('2026-04-01', [[40, '100']], ['currency_code' => 'USD'])));
        $s = $this->sale();
        $this->assertSame([2, 2, 3, 3, 0, 0], [$s['orders'], $s['billed'], $s['documents'], $s['linked'], $s['unlinked'], $s['stray']]);
        $this->assertSame([[2, 0], [1, 2]], array_map(fn ($x) => [$x['done'], $x['waiting']], $s['steps']));
    }

    /** فاتورةٌ مربوطةٌ بأمرٍ أُلغي: لا هي في الأيّام ولا في «بلا أمر» ولا في «أمرُها ليس عندنا» */
    public function test_an_invoice_of_a_cancelled_order_is_not_dropped_in_silence(): void
    {
        $this->bill('2026-03-11', '60', $this->line($this->order('2026-03-01', [[40, '100']], ['state' => 'cancel'])));
        $s = $this->sale();
        $this->assertSame([1, 0], [$s['documents'], $s['billed']]);
        $this->assertTrue($s['unlinked'] + $s['stray'] > 0 || $s['notes'] !== [], 'فاتورةٌ من 1 لا يقول عنها القسمُ شيئاً');
    }

    /** الهجرةُ تُراجع ثم تُعاد: الأعمدةُ فارغةٌ والمؤشّرُ بنسخته، فلا يُقال «لا أمرَ وراءها» */
    public function test_after_rolling_back_and_migrating_again_the_links_are_unknown(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') $this->markTestSkipped('تغييرُ الجداول يُنهي المعاملة هنا');
        $this->bill('2026-03-11', '60', $this->line($this->order('2026-03-01', [[40, '100']])));
        $this->assertSame([1, 0], [$this->sale()['linked'], $this->sale()['unlinked']]);
        $m = require database_path('migrations/' . basename(glob(database_path('migrations/2027_01_24_000101*'))[0]));
        $m->down();
        $m->up();
        $s = $this->sale();
        $this->assertSame([false, 0], [$s['state'] === 'ok', $s['unlinked']], 'قيل «لا أمرَ وراءها في أودو» ولم يُقرأ الرابط');
    }
}
