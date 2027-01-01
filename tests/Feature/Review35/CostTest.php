<?php

namespace Tests\Feature\Review35;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** كلفةُ القوائم مع دفاترَ كبيرة: لا سؤالَ لكلِّ حسابٍ ولا لكلِّ طرف، ولا سؤالَ يزيد بطول التاريخ. تُعدّ الأسئلةُ لا الثواني: الثواني قرعةٌ على آلةٍ محمَّلة */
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
        foreach ($f as $x) $this->book($x, '2026-06-05', [[1, '5', '0'], [4, '0', '5']]);
        $small = $this->asked();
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
        $large = $this->asked();
        $this->assertLessThanOrEqual($small, $large);
        $this->assertLessThanOrEqual(200, $large, 'خمسُ شركات');
    }

    private function asked(string $from = '2026-06-01'): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $c = $this->built($from);
        $n = count(DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame([], self::why($c));

        return $n;
    }

    /** كلُّ عضوٍ يزيد ما زاده الذي قبله: لا سؤالَ لكلِّ شركتين */
    public function test_queries_grow_with_members_and_not_with_pairs(): void
    {
        $this->bootGroup();
        $names = ['أمّ سالم', 'نخيل الشرق', 'جبال الحجر', 'دروب المدينة', 'ساحل العود', 'وادي الرمل', 'قلعة النور', 'مرسى الخليج'];
        $f = array_map(fn (string $n) => $this->firm($n), $names);
        for ($i = 1; $i < 8; $i++) $this->owns($f[$i][2], 'م', '100', $f[0][2]);
        foreach ($f as $x) $this->book($x, '2026-06-05', [[1, '5', '0'], [4, '0', '5']]);
        foreach ($f as $i => $x) foreach ($f as $j => $y) if ($i !== $j) $this->known($x, $y);
        $n = [];
        foreach ([2, 4, 6, 8] as $k) {
            $some = array_slice($f, 0, $k);
            $this->policy($this->grouped("م{$k}", $f[0][0], array_map(fn ($x) => $x[0], array_slice($some, 1))), $some);
            $n[$k] = $this->asked();
        }
        $said = json_encode($n);
        $this->assertLessThanOrEqual(2 * ($n[4] - $n[2]), $n[8] - $n[6], $said);
    }

    /** ثلاثُ سنينَ قبل الفترة بعملةٍ أخرى وسعرٍ كلَّ شهر: الأسئلةُ كما هي */
    public function test_queries_do_not_grow_with_history(): void
    {
        $this->bootGroup();
        $f = [$a, $b] = [$this->firm('أمّ سالم'), $this->firm('نخيل الشرق', 'SAR')];
        $this->owns($b[2], 'م', '100', $a[2], [], '2020-01-01');
        $this->policy($this->grouped('طويلة', $a[0], [$b[0]], '2023-01-01'), $f);
        $this->rate('SAR', 'KWD', '0.08', '2023-01-01');
        for ($m = 0; $m < 42; $m++) if ($m > 0) $this->rate('SAR', 'KWD', '0.08', now()->setDate(2023, 1 + $m, 1)->toDateString());
        $this->book($b, '2026-06-05', [[1, '5', '0'], [4, '0', '5']]);
        $this->book($a, '2026-06-05', [[1, '5', '0'], [4, '0', '5']]);
        $short = $this->asked();
        for ($m = 0; $m < 41; $m++) $this->book($b, now()->setDate(2023, 1 + $m, 10)->toDateString(), [[1, '5', '0'], [4, '0', '5']]);
        $this->assertLessThanOrEqual($short, $this->asked());
        $this->assertLessThanOrEqual($short, $this->asked('2025-07-01'));
    }
}
