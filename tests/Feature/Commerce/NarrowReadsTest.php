<?php

namespace Tests\Feature\Commerce;

use App\Support\Metrics\Commerce\CustomerBook;
use App\Support\Metrics\SalesMetrics;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MoneySum;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** القراءةُ الأضيقُ لا تبدّل رقماً: تُقابَل بحسابٍ صفّاً صفّاً، بشركتَي مصدرٍ وفروعٍ وعملةٍ أخرى وأوامرَ بلا عميل */
class NarrowReadsTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 10:00:00');
        $this->bootMirror();
        foreach (range(0, 40) as $m) $this->rate('USD', 'KWD', '0.30' . (11 + $m) . '000000', now()->startOfMonth()->subMonths($m)->toDateString());
        $two = $this->source($this->co, 'KWD', 2, $this->src->connection_id);
        foreach ([$this->src, $two] as $s) $this->synced($s, '2026-12-30 20:59:59', null);
        DB::table('odoo_sales_orders')->delete();
        foreach ([$this->src, $two] as $s) $this->order('2023-01-01', [], ['lines_subtotal' => '1'], $s);
        for ($p = 1; $p <= 24; $p++) $this->customer(100 + $p, "عميل {$p}", $p % 4 === 0 ? 100 + $p - 1 : ($p % 5 === 0 ? null : 100 + $p));
        for ($i = 1; $i <= 600; $i++) {
            $x = crc32("o{$i}");
            $p = $i % 41 === 0 ? null : 101 + $x % 26;   // و١٢٥ و١٢٦ بلا صفٍّ في الأطراف
            $quiet = $p !== null && intdiv($p - 101, 4) % 2 === 0;   // الأصلُ وفرعُه معاً
            $day = now()->subDays(1 + intdiv($x, 97) % ($quiet ? 300 : 700) + ($quiet ? 400 : 0))->toDateString();
            $cur = $i % 9 === 0 ? 'USD' : 'KWD';
            $amount = sprintf('%d.%06d', $x % 400, $x % 999999);
            if ($p === 103 && $i % 2 === 0) $this->order($day, [], ['partner_odoo_id' => 104, 'lines_subtotal' => '1.5'], $two);   // فرعان في يومٍ واحد
            $this->order($day, [], ['partner_odoo_id' => $p, 'currency_code' => $cur, 'lines_subtotal' => $amount, 'state' => $i % 17 === 0 ? 'draft' : 'sale'], $i % 3 === 0 ? $two : $this->src);
        }
    }

    /** من الصفوف نفسِها بلا تجميعٍ في القاعدة: الأجنبيُّ يُجمع لكلِّ عميلٍ ويومٍ ثم يُحوَّل @return array<string, array{amount: string, days: array<string, int>}> */
    private function paper(string $from, string $to): array
    {
        $of = DB::table('odoo_partners')->pluck('commercial_odoo_id', 'odoo_id');
        $sum = $days = [];
        foreach (DB::table('odoo_sales_orders')->where('state', 'sale')->orderBy('odoo_id')->get() as $o) {
            $day = substr((string) $o->order_day, 0, 10);
            if ($day < $from || $day > $to) continue;
            $key = $o->partner_odoo_id === null ? 'none' : 'c:' . $o->connection_id . ':' . ($of[$o->partner_odoo_id] ?? $o->partner_odoo_id);
            $at = $o->currency_code . '|' . ($o->currency_code === 'KWD' ? '' : $day);
            $sum[$key][$at] = \Brick\Math\BigDecimal::of((string) $o->lines_subtotal)->plus($sum[$key][$at] ?? 0);
            $days[$key][$day] = ($days[$key][$day] ?? 0) + 1;
        }
        $out = [];
        foreach ($sum as $key => $of) {
            $m = new MoneySum('KWD', new CurrencyConverter(new HubExchangeRates()));
            foreach ($of as $at => $v) $m->add($v, explode('|', $at)[0], explode('|', $at)[1]);
            ksort($days[$key]);
            $out[$key] = ['amount' => $m->total()->toString(), 'days' => $days[$key]];
        }

        return $out;
    }

    public function test_by_customer_and_year_on_year_equal_the_rows_themselves(): void
    {
        $a = (array) SalesMetrics::compare($this->owner, $this->q('2025-12-31', '2026-12-30', 'customer', cmp: 'last_year', limit: 50));
        $this->assertSame('ok', $a['state']);
        [$now, $before] = [$this->paper('2025-12-31', '2026-12-30'), $this->paper($a['comparable']->from(), $a['comparable']->to())];
        $seen = 0;
        foreach ($a['groups'] as $g) {
            if ($g['kind'] === 'difference') continue;
            $this->assertSame([$now[$g['key']]['amount'] ?? '0.000', $before[$g['key']]['amount'] ?? '0.000'], [$g['current'], $g['previous']], $g['key']);
            $seen++;
        }
        $this->assertCount($seen, $now + $before);
        $this->assertGreaterThan(15, $seen);
    }

    public function test_who_stopped_and_segments_equal_the_rows_themselves(): void
    {
        $book = CustomerBook::forCompany($this->co->id);
        $r = $book->lapsed();
        $paper = $this->paper($r['window']['from'], $r['window']['to']);
        unset($paper['none']);
        $this->assertSame([count(array_filter($paper, fn ($p) => count($p['days']) >= CustomerBook::RHYTHM_MIN)), count(array_filter($paper, fn ($p) => count($p['days']) < CustomerBook::RHYTHM_MIN))], [$r['regular'], $r['irregular']]);
        $this->assertNotSame([], $r['rows']);
        foreach ($r['rows'] as $key => $x) {
            $days = array_keys($paper[$key]['days']);
            $gaps = array_map(fn ($i) => (int) round((strtotime($days[$i] . ' UTC') - strtotime($days[$i - 1] . ' UTC')) / 86400), range(1, count($days) - 1));
            $this->assertSame([array_sum($paper[$key]['days']), count($days), $days[0], end($days), max($gaps), $paper[$key]['amount']], [$x['orders'], $x['visits'], $x['first'], $x['last'], $x['longest'], $x['amount']], $key);
        }
        $s = $book->segments();
        $paper = $this->paper($s['window']['from'], $s['window']['to']);
        foreach ($s['members'] as $key => $m) $this->assertSame([$paper[$key]['amount'], array_sum($paper[$key]['days'])], [$m['amount'], $m['orders']], $key);
        $this->assertCount(count($s['members']) + 1, $paper);
    }
}
