<?php

namespace Tests\Feature\Books;

use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Receipts;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use Illuminate\Support\Facades\DB;

class BooksAgingTest extends BooksCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-07-20 10:00:00');
        $this->booksOn(throughUtc: '2026-07-20 06:00:00');
        $this->chart();
        $this->partner(7, 'شركة النور');
        $this->partner(8, 'مؤسسة الظلّ');
    }

    private function books(?\App\Models\User $u = null): Books
    {
        return Books::for($u ?? $this->owner, $this->co->id);
    }

    /** @return array{0: int, 1: int} سطرُ الفاتورة C وسطرُ دفعتها — المثالُ المحسوبُ في Premier بتاريخ 2026-06-30 */
    private function premier(): array
    {
        $line = fn (string $amount, string $day, ?string $due, int $partner, string $name) => $this->entry($day, [[12, $amount, '0', ['due_day' => $due, 'partner_odoo_id' => $partner]], [40, '0', $amount]], ['move_name' => $name])[0];
        $line('6000', '2026-06-15', '2026-07-15', 7, 'INV-A');
        $line('3000', '2026-05-11', '2026-06-10', 8, 'INV-B');
        $c = $line('10000', '2026-02-01', '2026-03-01', 7, 'INV-C');
        $pay = $this->entry('2026-06-25', [[10, '10000', '0'], [12, '0', '10000', ['partner_odoo_id' => 7]]], ['move_name' => 'PAY-C'])[1];

        return [$c, $pay];
    }

    /** @return array<string, string> */
    private static function buckets(array $s): array
    {
        return array_column($s['buckets'], 'amount', 'key');
    }

    public function test_receivables_age_from_the_due_day_less_what_was_matched_by_that_day(): void
    {
        [$c, $pay] = $this->premier();
        $this->reconcile($c, $pay, '10000', '2026-06-25');
        $s = Aging::summary($this->books(), 'receivable', '2026-06-30');
        $this->assertSame('ok', $s['state'], (string) $s['reason']);
        $this->assertSame(['current' => '6000.000', 'd30' => '3000.000', 'd60' => '0.000', 'd90' => '0.000', 'older' => '0.000'], self::buckets($s));
        $this->assertSame(['9000.000', '3000.000', '0.000', 2, 2, []], [$s['total'], $s['overdue'], $s['unapplied'], $s['documents'], $s['parties'], $s['gaps']]);
    }

    public function test_a_match_dated_later_leaves_the_invoice_open_and_the_payment_negative_on_its_own_line(): void
    {
        [$c, $pay] = $this->premier();
        $this->reconcile($c, $pay, '10000', '2026-07-05');
        $b = $this->books();
        $s = Aging::summary($b, 'receivable', '2026-06-30');
        $this->assertSame(['current' => '6000.000', 'd30' => '-7000.000', 'd60' => '0.000', 'd90' => '0.000', 'older' => '10000.000'], self::buckets($s));
        $this->assertSame(['9000.000', '-10000.000', []], [$s['total'], $s['unapplied'], $s['gaps']]);
        $rows = Aging::documents($b, 'receivable', '2026-06-30');
        $this->assertSame(['INV-C', 'INV-B', 'PAY-C', 'INV-A'], array_column($rows->items(), 'name'));
        $this->assertSame(['10000.000', '3000.000', '-10000.000', '6000.000'], array_column($rows->items(), 'residual'));
        $this->assertSame([121, 20, 5, 0], array_column($rows->items(), 'days_late'));
        // بعد يوم التسوية أُغلقا معاً
        $this->assertSame('0.000', Aging::summary($b, 'receivable', '2026-07-10')['unapplied']);
    }

    public function test_parties_add_up_to_the_total_and_open_to_their_documents(): void
    {
        $this->premier();
        $b = $this->books();
        $p = collect(Aging::parties($b, 'receivable', '2026-06-30')->items());
        $this->assertSame([['شركة النور', '6000.000', '2026-03-01'], ['مؤسسة الظلّ', '3000.000', '2026-06-10']], $p->map(fn ($r) => [$r['name'], $r['total'], $r['oldest_due']])->all());
        $docs = Aging::documents($b, 'receivable', '2026-06-30', $p[1]['key']);
        $this->assertSame([['INV-B', 'مؤسسة الظلّ']], array_map(fn ($r) => [$r['name'], $r['party']], $docs->items()));
        $this->assertSame(['INV-C'], array_column(Aging::documents($b, 'receivable', '2026-06-30', null, 'older')->items(), 'name'));
    }

    public function test_the_bucket_edges(): void
    {
        foreach (['2026-06-30' => 'current', '2026-06-29' => 'd30', '2026-05-31' => 'd30', '2026-05-30' => 'd60', '2026-05-01' => 'd60', '2026-04-30' => 'd90', '2026-04-01' => 'd90', '2026-03-31' => 'older'] as $due => $bucket) {
            DB::table('odoo_ledger_lines')->delete();
            $this->entry('2026-01-05', [[12, '10', '0', ['due_day' => $due]], [40, '0', '10']]);
            $this->assertSame('10.000', self::buckets(Aging::summary($this->books(), 'receivable', '2026-06-30'))[$bucket], $due);
        }
    }

    public function test_payables_are_positive_when_owed_and_a_line_without_a_due_day_ages_from_its_entry(): void
    {
        $this->entry('2026-04-20', [[50, '80', '0'], [21, '0', '80', ['partner_odoo_id' => 8]]]);
        $s = Aging::summary($this->books(), 'payable', '2026-06-30');
        $this->assertSame(['80.000', '80.000', []], [$s['total'], self::buckets($s)['d90'], $s['gaps']]);
    }

    public function test_a_half_imported_match_is_said_with_its_difference(): void
    {
        [$c] = $this->premier();
        $this->reconcile($c, 123456, '250.5', '2026-06-25');
        $s = Aging::summary($this->books(), 'receivable', '2026-06-30');
        $this->assertSame([['aging_difference', '250.500']], array_map(fn ($g) => [$g['code'], $g['amount']], $s['gaps']));
        $this->reconcile($c, 123456, '1', null);
        $this->assertContains('undated_reconciles', array_column(Aging::summary($this->books(), 'receivable', '2026-06-30')['gaps'], 'code'));
    }

    public function test_receipts_count_customers_money_only_and_say_what_is_unclear(): void
    {
        $this->payment('2026-02-01', '1');
        foreach (['100', '50.125'] as $a) $this->payment('2026-06-05', $a);
        $this->payment('2026-06-06', '20', ['internal_transfer' => null]);
        $this->payment('2026-06-06', '7', ['internal_transfer' => true]);
        $this->payment('2026-06-06', '8', ['direction' => 'outbound']);
        $this->payment('2026-06-06', '9', ['party' => 'supplier']);
        $this->payment('2026-06-06', '11', ['state' => 'draft']);
        $this->payment('2026-06-06', '12', ['removed_at' => now()]);
        $this->payment('2026-05-05', '200');
        $r = DateRange::of('2026-06-01', '2026-06-30', 'month');
        $x = Receipts::compare($this->books(), $r);
        $this->assertSame(['170.125', '200.000', '-29.875', 3, 1], [$x['current'], $x['previous'], $x['delta'], $x['count'], $x['unclassified']]);
        $this->assertStringContainsString('لا يُعرف عن 1', implode(' ', $x['notes']));
        $rows = Receipts::documents($this->books(), $r);
        $this->assertSame(3, $rows->total());
        $this->assertSame('170.125', (string) collect($rows->items())->reduce(fn ($c, $i) => $c->plus($i['amount']), \Brick\Math\BigDecimal::zero()));

        // عملةٌ بلا سعرٍ مؤرّخ: لا رقمَ ناقصٌ بصمت
        $this->payment('2026-06-07', '10', ['currency_code' => 'USD']);
        $x = Receipts::compare($this->books(), $r);
        $this->assertSame([Unavailable::MISSING_EXCHANGE_RATE, null], [$x['state'], $x['current']]);
        $this->rate('USD', 'KWD', '0.3', '2026-06-07');
        $this->assertSame('173.125', Receipts::compare($this->books(), $r)['current']);
    }
}
