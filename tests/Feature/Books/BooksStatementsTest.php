<?php

namespace Tests\Feature\Books;

use App\Models\Setting;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Cash;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use Illuminate\Support\Facades\DB;

class BooksStatementsTest extends BooksCase
{
    private function books(): Books
    {
        return Books::for($this->owner, $this->co->id);
    }

    /** @return array<string, array<string, ?string>> مفتاحُ السطر ⇒ مبالغُه */
    private static function amounts(array $s): array
    {
        return array_column($s['lines'], 'amounts', 'key');
    }

    public function test_profit_reads_posted_lines_by_entry_day_and_compares_the_month_before(): void
    {
        $this->story();
        $s = Statements::profit($this->books(), DateRange::of('2026-05-01', '2026-05-31', 'month'));
        $this->assertSame('ok', $s['state'], (string) $s['reason']);
        $this->assertSame(['income' => '1000.250', 'cost_of_sales' => '400.100', 'expenses' => '150.000', 'gross' => '600.150', 'net' => '450.150'], array_intersect_key($s['figures'], array_flip(['income', 'cost_of_sales', 'expenses', 'gross', 'net'])));
        $this->assertSame(['500.000', '−49.850', 'down'], [$s['figures']['previous']['net'], str_replace('-', '−', $s['figures']['delta']), $s['figures']['direction']]);
        $this->assertSame([], $s['gaps']);
        $a = self::amounts($s);
        $this->assertSame(['amount' => '1000.250', 'previous' => '500.000'], $a['account:' . $this->src->id . ':40']);
        $this->assertSame(['amount' => '450.150', 'previous' => '500.000'], $a['net']);
    }

    public function test_no_posted_cost_means_no_gross_profit_and_says_so(): void
    {
        $this->chart();
        $this->entry('2026-05-10', [[10, '100', '0'], [40, '0', '100']]);
        $s = Statements::profit($this->books(), DateRange::of('2026-05-01', '2026-05-31', 'month'));
        $this->assertNull($s['figures']['gross']);
        $this->assertNull($s['figures']['cost_of_sales']);
        $line = collect($s['lines'])->firstWhere('key', 'gross');
        $this->assertStringContainsString('لا تكلفةَ', $line['note']);
        $this->assertSame('100.000', $s['figures']['net']);
    }

    public function test_an_account_without_a_kind_is_shown_with_its_amount_and_not_guessed(): void
    {
        $this->story();
        $this->account(90, '9000', 'حسابٌ غامض', null);
        $this->account(91, '9001', 'نوعٌ جديد', 'asset_quantum');
        $this->entry('2026-05-12', [[90, '30', '0'], [91, '12.5', '0'], [10, '0', '42.5']]);
        $s = Statements::profit($this->books(), DateRange::of('2026-05-01', '2026-05-31', 'month'));
        $this->assertSame('450.150', $s['figures']['net'], 'لا يدخل الربحَ بالتخمين');
        $this->assertSame([['unplaced', '42.500']], array_map(fn ($g) => [$g['code'], $g['amount']], $s['gaps']));
        $this->assertStringContainsString('42.500', $s['gaps'][0]['text']);
        $b = Statements::balance($this->books(), '2026-05-31');
        $this->assertSame([['unplaced', '42.500']], array_map(fn ($g) => [$g['code'], $g['amount']], $b['gaps']));
        $t = Statements::trial($this->books(), DateRange::of('2026-05-01', '2026-05-31', 'month'));
        $this->assertSame('30.000', self::amounts($t)['account:' . $this->src->id . ':90']['closing']);
    }

    public function test_balance_sheet_balances_and_splits_undistributed_profit_at_the_fiscal_year(): void
    {
        $this->story();
        $s = Statements::balance($this->books(), '2026-05-31');
        $f = $s['figures'];
        $this->assertSame([], $s['gaps']);
        $this->assertSame($f['assets'], $f['claims']);
        $this->assertSame(['200.000', '950.150', '2026-01-01'], [$f['result_before'], $f['result_of_year'], $s['year_start']]);

        // السنةُ من مايو: ما سبقه انتقل إلى السطر الأوّل، والمجموعُ لم يتغيّر
        Setting::updateOrCreate(['key' => 'books.year_start'], ['value' => '05-01']);
        \Illuminate\Support\Facades\Cache::forget('settings:all');
        $m = Statements::balance($this->books(), '2026-05-31')['figures'];
        $this->assertSame(['700.000', '450.150', $f['equity']], [$m['result_before'], $m['result_of_year'], $m['equity']]);
    }

    public function test_trial_balance_adds_up_and_an_unbalanced_entry_is_named_with_its_amount(): void
    {
        $this->story();
        $r = DateRange::of('2026-05-01', '2026-05-31', 'month');
        $t = Statements::trial($this->books(), $r);
        $this->assertSame([], $t['gaps']);
        $this->assertSame(['0.000', '0.000'], [$t['figures']['opening'], $t['figures']['closing']]);
        $this->assertSame($t['figures']['debit'], $t['figures']['credit']);

        $this->entry('2026-05-20', [[10, '75.5', '0'], [40, '0', '70']]);
        foreach ([Statements::trial($this->books(), $r), Statements::profit($this->books(), $r), Statements::balance($this->books(), '2026-05-31'), Statements::cashFlow($this->books(), $r)] as $s) {
            $g = collect($s['gaps'])->firstWhere('code', 'unbalanced');
            $this->assertSame('5.500', $g['amount'] ?? null, $s['kind']);
            $this->assertStringContainsString('5.500', $g['text']);
        }
    }

    public function test_cash_movement_explains_the_change_by_its_other_side(): void
    {
        $this->story();
        $s = Statements::cashFlow($this->books(), DateRange::of('2026-05-01', '2026-05-31', 'month'));
        $a = self::amounts($s);
        $this->assertSame([], $s['gaps']);
        $this->assertSame('300.000', $a['from:asset_receivable']['amount'], 'ما قُبض من العملاء');
        $this->assertSame('-150.000', $a['from:expense']['amount']);
        $this->assertSame(['1700.000', '150.000', '1850.000'], [$s['figures']['opening'], $s['figures']['net'], $s['figures']['closing']]);
        $this->assertSame('1850.000', Cash::at($this->books(), '2026-05-31')['total']);
    }

    public function test_drafts_and_removed_lines_are_outside_every_figure(): void
    {
        $this->story();
        $r = DateRange::of('2026-05-01', '2026-05-31', 'month');
        $before = Statements::trial($this->books(), $r)['figures'];
        $this->entry('2026-05-09', [[10, '999', '0'], [40, '0', '999']], ['state' => 'draft']);
        $this->entry('2026-05-09', [[10, '888', '0'], [40, '0', '888']], ['removed_at' => now()]);
        $this->assertSame($before, Statements::trial($this->books(), $r)['figures']);
    }

    public function test_every_line_opens_to_the_ledger_lines_that_made_it(): void
    {
        $this->story();
        $b = $this->books();
        $r = DateRange::of('2026-05-01', '2026-05-31', 'month');
        $checked = 0;
        foreach (['profit' => 'amount', 'balance' => 'amount', 'trial' => null, 'cashflow' => 'amount'] as $kind => $column) {
            foreach (Statements::of($b, $kind, $r)['lines'] as $l) {
                if ($l['open'] === null) continue;
                $p = LedgerEvidence::page($b, $l['open']);
                $total = \Brick\Math\BigDecimal::of($p['total']);
                $shown = $column === null ? \Brick\Math\BigDecimal::of($l['amounts']['closing'])->minus(isset($l['open']['from']) ? $l['amounts']['opening'] : 0) : \Brick\Math\BigDecimal::of($l['amounts'][$column]);
                $this->assertTrue($total->abs()->isEqualTo($shown->abs()), "{$kind} {$l['key']}: {$shown} وسطورُه {$total}");
                $this->assertGreaterThan(0, $p['rows']->total());
                $checked++;
            }
        }
        $this->assertGreaterThan(15, $checked);
    }

    public function test_two_books_currencies_are_not_added(): void
    {
        $this->story();
        $this->entry('2026-05-09', [[10, '5', '0'], [40, '0', '5']], ['currency_code' => 'SAR']);
        $s = Statements::profit($this->books(), DateRange::of('2026-05-01', '2026-05-31', 'month'));
        $this->assertSame([Unavailable::MIXED_BOOKS, null, null], [$s['state'], $s['figures'], $s['currency']]);
        $this->assertStringContainsString('KWD', $s['reason']);
    }

    public function test_unknown_is_not_zero_before_coverage_or_before_the_first_import(): void
    {
        $this->story();
        $r = fn (string $a, string $z) => DateRange::of($a, $z, 'days');
        $s = Statements::profit($this->books(), $r('2019-01-01', '2019-01-31'));
        $this->assertSame([Unavailable::BEFORE_COVERAGE, null], [$s['state'], $s['figures']]);
        // فترةٌ معلومةٌ ومقابلتُها قبل أوّل قيد: رقمٌ بلا مقارنة
        $s = Statements::profit($this->books(), $r('2025-11-01', '2025-11-30'));
        $this->assertSame(['ok', '200.000', null, null], [$s['state'], $s['figures']['net'], $s['figures']['previous'], $s['figures']['delta']]);
        $this->assertNotNull($s['comparison_reason']);
        // يومٌ لم يصله الاستيراد: تُقصّ الفترة ويُقال
        $this->booksOn(throughUtc: '2026-05-20 09:00:00');
        $s = Statements::profit($this->books(), $r('2026-05-01', '2026-05-31'));
        $this->assertSame('2026-05-19', $s['period']['to']);
        $this->assertStringContainsString('2026-05-19', $s['notes'][0]);
        DB::table('odoo_sync_cursors')->where('entity', 'accounts@' . $this->src->odoo_id)->delete();
        $this->assertSame(Unavailable::NEVER_SYNCED, Statements::balance($this->books(), '2026-05-31')['state']);
    }

    public function test_the_cursor_is_of_this_company_and_an_uninstalled_model_is_said(): void
    {
        $this->story();
        $day = '2026-05-31';
        // شركةٌ ثانيةٌ في الحساب نفسِه لم يكتمل استيرادُها: لا تمسّ الأولى
        $sister = \App\Models\Mirror\OdooCompany::create(['connection_id' => $this->src->connection_id, 'odoo_id' => 2, 'name' => 'أخت', 'currency_code' => 'KWD', 'company_id' => $this->company('شركة باء')->id]);
        $this->booksOn($sister->company, $sister);
        DB::table('odoo_sync_cursors')->where('entity', 'like', '%@2')->update(['first_completed_at' => null, 'complete_through_utc' => null]);
        $this->assertSame('ok', Statements::balance($this->books(), $day)['state']);

        DB::table('odoo_sync_cursors')->where('entity', 'reconciles@' . $this->src->odoo_id)->update(['absent_at' => now()]);
        $a = Aging::summary($this->books(), 'receivable', $day);
        $this->assertSame([Unavailable::NOT_INSTALLED, null], [$a['state'], $a['total']]);
        $this->assertStringContainsString('غيرُ مثبّتٍ في المصدر', $a['reason']);
        $this->assertSame('ok', Statements::balance($this->books(), $day)['state'], 'وما لا يحتاجه يبقى');
    }

    public function test_cash_across_weeks_ends_at_the_balance_of_the_day(): void
    {
        $this->story();
        $c = Cash::at($this->books(), '2026-05-31', 4);
        $this->assertSame(['2026-05-03', '2026-05-10', '2026-05-17', '2026-05-24', '2026-05-31'], array_column($c['weeks'], 'day'));
        $this->assertSame(['1700.000', '1700.000', '2000.000', '1850.000', '1850.000'], array_column($c['weeks'], 'amount'));
        $this->assertSame([['1850.000']], array_map(fn ($a) => [$a['amount']], $c['accounts']));
    }
}
