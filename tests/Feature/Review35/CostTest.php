<?php

namespace Tests\Feature\Review35;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** كلفةُ القوائم مع دفاترَ كبيرة: لا سؤالَ لكلِّ حسابٍ ولا لكلِّ طرف، ولا ثوانيَ في مقابلة الأسماء */
class CostTest extends TestCase
{
    use ReviewWorld;

    public function test_large_books(): void
    {
        $this->bootGroup();
        $f = [];
        for ($i = 0; $i < 5; $i++) $f[] = $this->firm(['أمّ سالم', 'نخيل الشرق', 'جبال الحجر', 'دروب المدينة', 'ساحل العود'][$i]);
        for ($i = 1; $i < 5; $i++) $this->owns($f[$i][2], 'م', '100', $f[0][2]);
        $g = $this->grouped('كبيرة', $f[0][0], array_map(fn ($x) => $x[0], array_slice($f, 1)));
        foreach ($f as $i => $x) foreach ($f as $j => $y) if ($i !== $j) $this->known($x, $y);
        $this->policy($g, $f);
        $measure = function (): array {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $t = microtime(true);
            $c = $this->built();
            $s = microtime(true) - $t;
            $n = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame([], self::why($c));

            return [$n, $s];
        };
        foreach ($f as $x) $this->book($x, '2026-06-05', [[1, '5', '0'], [4, '0', '5']]);
        [$small, $a] = $measure();
        foreach ($f as $x) {
            $rows = $lines = $acc = [];
            $base = ['connection_id' => $x[1]->connection_id];
            for ($k = 0; $k < 300; $k++) $acc[] = $base + ['id' => (string) Str::uuid(), 'odoo_company_id' => $x[1]->id, 'odoo_id' => 1000 + $k, 'code' => (string) (6000 + $k), 'name' => "مصروف {$k}", 'kind' => 'expense'];
            for ($k = 0; $k < 5000; $k++) {
                $rows[] = $base + ['id' => (string) Str::uuid(), 'odoo_id' => 10000 + $k, 'name' => "مؤسسة الزبون رقم {$k} للتجارة العامة والمقاولات"];
                foreach ([[2, '3', '0'], [1000 + $k % 300, '0', '3']] as $q => $l) $lines[] = $base + ['id' => (string) Str::uuid(), 'odoo_company_id' => $x[1]->id, 'odoo_id' => 100000 + $k * 2 + $q, 'move_odoo_id' => 100000 + $k, 'move_name' => 'M', 'move_type' => 'entry', 'state' => 'posted', 'account_odoo_id' => $l[0], 'entry_day' => '2026-06-07', 'currency_code' => 'KWD', 'debit' => $l[1], 'credit' => $l[2], 'partner_odoo_id' => 10000 + $k];
            }
            foreach (['odoo_accounts' => $acc, 'odoo_partners' => $rows, 'odoo_ledger_lines' => $lines] as $t => $all) foreach (array_chunk($all, 200) as $some) DB::table($t)->insert($some);
        }
        [$large, $b] = $measure();
        $this->assertLessThanOrEqual($small, $large);
        $this->assertLessThan(5, $b, 'خمسُ شركاتٍ بخمسة آلاف طرفٍ لكلٍّ منها');
    }
}
