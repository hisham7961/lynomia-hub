<?php

namespace Tests\Feature\Review2;

use App\Models\Setting;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Cash;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;

/** ما راجعته المراجعةُ ووجدته صحيحاً: الأرقامُ تُعاد من السطور حلقةً حلقةً خارج كود الدفاتر، ثم تُقابَل به */
class BooksRecountTest extends BooksCase
{
    /** @var list<array{line: int, day: string, due: string, account: int, v: int}> بالفلس، مدينٌ موجب */
    private array $lines = [];

    /** @var list<array{debit: int, credit: int, amount: int, day: string}> */
    private array $matches = [];

    private static function kd(int $fils): string
    {
        return (string) BigDecimal::ofUnscaledValue($fils, 3);
    }

    /** @param list<array{0: int, 1: int, 2?: string}> $rows [حساب، مبلغٌ بالفلس (مدينٌ موجب)، استحقاق] @return list<int> */
    private function ledger(string $day, array $rows): array
    {
        $ids = $this->entry($day, array_map(fn ($r) => [$r[0], self::kd(max(0, $r[1])), self::kd(max(0, -$r[1])), isset($r[2]) ? ['due_day' => $r[2]] : []], $rows));
        foreach ($rows as $i => $r) $this->lines[] = ['line' => $ids[$i], 'day' => $day, 'due' => $r[2] ?? $day, 'account' => $r[0], 'v' => $r[1]];

        return $ids;
    }

    private function pair(int $debit, int $credit, int $amount, string $day): void
    {
        $this->reconcile($debit, $credit, self::kd($amount), $day);
        $this->matches[] = compact('debit', 'credit', 'amount', 'day');
    }

    private function balanceOf(callable $which, string $to, string $from = '0000-00-00'): int
    {
        return array_sum(array_map(fn ($l) => $which($l['account']) && $l['day'] >= $from && $l['day'] <= $to ? $l['v'] : 0, $this->lines));
    }

    /** @return array<string, int> */
    private function ages(int $account, int $sign, string $day): array
    {
        $out = ['current' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'older' => 0];
        foreach ($this->lines as $l) {
            if ($l['account'] !== $account || $l['day'] > $day) continue;
            $rest = $l['v'];
            foreach ($this->matches as $m) {
                if ($m['day'] > $day) continue;
                if ($m['debit'] === $l['line']) $rest -= $m['amount'];
                if ($m['credit'] === $l['line']) $rest += $m['amount'];
            }
            $late = (int) round((strtotime($day . ' UTC') - strtotime($l['due'] . ' UTC')) / 86400);
            $out[$late <= 0 ? 'current' : ($late <= 30 ? 'd30' : ($late <= 60 ? 'd60' : ($late <= 90 ? 'd90' : 'older')))] += $rest * $sign;
        }

        return $out;
    }

    /** دفترُ ثلاثِ سنوات: فواتيرُ تُسدَّد على دفعات، ودفعاتٌ مقدّمةٌ تُطابَق لاحقاً، وإشعاراتُ دائن، ومورّدون، وقيودٌ نقديّة */
    private function book(): void
    {
        mt_srand(20260615);
        $this->chart();
        $this->ledger('2023-12-31', [[10, 50_000_000], [30, -50_000_000]]);
        $d = fn (int $plus) => date('Y-m-d', strtotime('2024-01-01 UTC') + $plus * 86400);
        for ($i = 0; $i < 90; $i++) {
            $at = mt_rand(0, 850);
            [$side, $other, $sign] = $i % 3 === 0 ? [21, 50, -1] : [12, 40, 1];
            $total = mt_rand(1, 900_000);
            [$inv] = $this->ledger($d($at), [[$side, $sign * $total, $d($at + mt_rand(0, 75))], [$other, -$sign * $total]]);
            $rest = $total;
            for ($k = mt_rand(0, 3); $k > 0 && $rest > 0; $k--) {
                $paid = $k === 1 && mt_rand(0, 1) ? $rest : mt_rand(1, $rest);
                $when = max(0, $at + mt_rand(-60, 120));   // قبل الفاتورة = دفعةٌ مقدّمة
                $credit = mt_rand(0, 4) === 0;             // إشعارُ دائنٍ بدلَ النقد
                $extra = mt_rand(0, 3) === 0 ? mt_rand(1, 5000) : 0;   // دفع أكثرَ ممّا عليه
                [$pay] = $this->ledger($d($when), [[$side, -$sign * ($paid + $extra)], [$credit ? $other : 10, $sign * ($paid + $extra)]]);
                $on = $d(max($at, $when) + mt_rand(0, 10));
                $sign > 0 ? $this->pair($inv, $pay, $paid, $on) : $this->pair($pay, $inv, $paid, $on);
                $rest -= $paid;
            }
            if ($i % 5 === 0) $this->ledger($d(mt_rand(0, 850)), [[60, $x = mt_rand(1, 90_000)], [10, -$x]]);
        }
    }

    public function test_every_age_on_any_past_day_equals_a_recount_and_the_account(): void
    {
        $this->book();
        $b = Books::for($this->owner, $this->co->id);
        foreach (['2024-02-29', '2024-12-31', '2025-01-01', '2025-06-17', '2026-02-28', '2026-06-14'] as $day) {
            foreach (['receivable' => [12, 1], 'payable' => [21, -1]] as $side => [$account, $sign]) {
                $s = Aging::summary($b, $side, $day);
                $want = $this->ages($account, $sign, $day);
                $this->assertSame(array_map([self::class, 'kd'], $want), array_column($s['buckets'], 'amount', 'key'), "{$side} {$day}");
                $this->assertSame([self::kd(array_sum($want)), []], [$s['total'], $s['gaps']]);
                $this->assertSame($s['total'], self::kd($sign * $this->balanceOf(fn ($a) => $a === $account, $day)), 'والأعمارُ رصيدُ الحساب');
                $docs = Aging::documents($b, $side, $day, null, null, 1, 5000);
                $this->assertSame([$s['documents'], $s['total']], [count($docs->items()), (string) array_reduce($docs->items(), fn ($c, $r) => $c->plus($r['residual']), BigDecimal::zero())]);
            }
        }
    }

    public function test_the_profit_of_the_fiscal_year_is_the_line_in_the_balance_sheet_and_cash_moves_agree(): void
    {
        $this->book();
        $result = fn (int $a) => in_array($a, [40, 50, 60], true);
        foreach (['01-01', '04-01', '03-01'] as $start) {
            Setting::updateOrCreate(['key' => 'books.year_start'], ['value' => $start]);
            Cache::forget('settings:all');
            $b = Books::for($this->owner, $this->co->id);
            foreach (['2024-02-29', '2024-12-31', '2025-03-31', '2025-04-01', '2026-06-14'] as $day) {
                $from = Books::yearStart($day);
                $bal = Statements::balance($b, $day);
                $f = $bal['figures'];
                $p = Statements::profit($b, DateRange::of($from, $day, 'days'))['figures']['net'];
                $this->assertSame([$p, self::kd(-$this->balanceOf($result, $day, $from))], [$f['result_of_year'], $p], "{$start} {$day}");
                $this->assertSame([$f['assets'], []], [$f['claims'], $bal['gaps']]);
                $cash = self::kd($this->balanceOf(fn ($a) => $a === 10, $day));
                $flow = Statements::cashFlow($b, DateRange::of($from, $day, 'days'))['figures'];
                $this->assertSame([$cash, $cash], [$flow['closing'], Cash::at($b, $day)['total']]);
                $this->assertSame($flow['closing'], (string) BigDecimal::of($flow['opening'])->plus($flow['net']));
            }
        }
    }

    /** سنةٌ أُقفل فيها حسابُ الأرباح غير الموزّعة إلى المحتجزة، كما يوصي أودو: الربحُ يدخل حقوقَ الملكيّة مرّةً واحدة */
    public function test_allocating_the_years_result_counts_it_once(): void
    {
        $this->story();
        $this->account(98, '999999', 'أرباح غير موزّعة', 'equity_unaffected');
        $this->account(31, '3100', 'أرباح محتجزة', 'equity_retained');
        $b = Books::for($this->owner, $this->co->id);
        $was = Statements::balance($b, '2026-05-31')['figures'];
        $this->entry('2025-12-31', [[98, '200', '0'], [31, '0', '200']]);
        $now = Statements::balance(Books::for($this->owner, $this->co->id), '2026-05-31')['figures'];
        $this->assertSame([$was['equity'], $was['assets'], '200.000'], [$now['equity'], $now['claims'], $now['result_before']]);
    }

    /** تسويةٌ بين فرعين يحمل أودو شركةَ أحدِهما: الفرقُ يُقال ولا يُخفى */
    public function test_a_match_across_two_branches_is_said_as_a_difference(): void
    {
        $this->chart();
        $branch = \App\Models\Mirror\OdooCompany::create(['connection_id' => $this->src->connection_id, 'odoo_id' => 2, 'name' => 'فرع', 'currency_code' => 'KWD', 'company_id' => $this->company('شركة الفرع')->id]);
        [$inv] = $this->entry('2026-05-01', [[12, '100', '0'], [40, '0', '100']]);
        [, $pay] = $this->entry('2026-05-05', [[10, '100', '0'], [12, '0', '100']], [], $branch);
        $this->reconcile($inv, $pay, '100', '2026-05-05');
        $s = Aging::summary(Books::for($this->owner, $this->co->id), 'receivable', '2026-05-31');
        $this->assertSame(['0.000', 'aging_difference', '100.000'], [$s['total'], $s['gaps'][0]['code'], $s['gaps'][0]['amount']]);
    }

    public function test_a_reader_whose_total_is_hidden_reads_nothing_on_any_door(): void
    {
        $this->story();
        $u = $this->reader([$this->co->id], ['entries' => ['v' => 1, 'export' => 1]] + $this->booksMatrix(), ['field_rules' => ['fin' => ['total' => 'hide']]]);
        if (hub_field_mode($u, 'fin', 'total') !== 'hide') $this->fail('القاعدةُ لم تُطبَّق في الاختبار');
        $this->actingAs($u);
        foreach (['index' => [], 'aging' => [], 'receipts' => [], 'statement' => ['kind' => 'profit'], 'lines' => ['section' => 'income', 'to' => '2026-05-31'], 'export' => ['what' => 'profit']] as $r => $x) {
            $this->get(route("companybooks.{$r}", $x + ['company' => $this->co->id]))->assertForbidden();
        }
        $this->assertNull(app(\App\Support\Ai\Ask\Tools\BooksProfitTool::class)->schema($u, []));
        $this->assertTrue(\App\Support\Collaboration\NotificationLink::withheld($u, ['link' => '/company-books?company=' . $this->co->id]));
    }

    /** بابُ الإشعار لا يتبدّل بتبديل شكل الرابط */
    public function test_the_notification_door_holds_for_every_books_path(): void
    {
        $other = $this->company('شركة باء');
        $u = $this->reader([$other->id], $this->booksMatrix());
        foreach (['', '/statement/trial', '/lines', '/aging', '/receipts', '/export/profit'] as $path) {
            foreach (["/company-books{$path}?company={$this->co->id}", url("/company-books{$path}?company={$this->co->id}"), "/company-books{$path}"] as $link) {
                $this->assertTrue(\App\Support\Collaboration\NotificationLink::withheld($u, ['link' => $link]), $link);
                $this->assertFalse(\App\Support\Collaboration\NotificationLink::withheld($this->owner, ['link' => $link]), $link);
            }
        }
    }
}
