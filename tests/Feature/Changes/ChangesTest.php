<?php

namespace Tests\Feature\Changes;

use App\Models\PaymentWatchLimit;
use App\Support\Insights\Changes\ChangeAnswer;
use App\Support\Insights\Changes\PaymentLimit;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Receipts;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesMetrics;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** كلُّ كاشفٍ برقمه: من التقرير القائم نفسِه، ومحسوبٌ على الورق */
class ChangesTest extends ChangesCase
{
    // ── الهامش ──

    public function test_the_margin_fall_is_read_from_the_income_statement(): void
    {
        $this->ledger();
        $a = $this->answer('margin');
        $this->assertSame(ChangeAnswer::OK, $a->state, (string) $a->reason);
        $this->assertTrue($a->judged);
        $this->assertCount(1, $a->changes);
        $c = $a->changes[0];
        // أبريل: (1000 − 400) ÷ 1000 = 60%. مايو: 50%. فما نقص من الربح 10% من 1000
        $f = self::facts($c);
        $this->assertSame(['50.0', '60.0', '100.000'], [$f['الهامش'], $f['الهامش في الشهر الذي قبله'], $f['ما نقص من الربح بهذا النزول']]);
        $this->assertSame(['2026-05', 'high', '2026-05-01', '2026-04-30'], [$c->subject, $c->severity, $c->period->from(), $c->against?->to()]);

        // والأرقامُ أرقامُ قائمة الدخل، كما تعرضها شاشتُها
        $b = Books::forCompany($this->co->id);
        $p = Statements::profit($b, DateRange::of('2026-05-01', '2026-05-31', 'month'))['figures'];
        $this->assertSame([$p['gross'], $p['income'], $p['cost_of_sales'], $p['previous']['gross']], [$f['الربح الإجماليّ'], $f['الإيراد في الدفاتر'], $f['تكلفة المبيعات'], $f['الربح الإجماليّ في الشهر الذي قبله']]);
        // ولا مبلغَ في عنوانه ولا نصِّه
        foreach (['500', '600', '1000', '100.000'] as $n) $this->assertStringNotContainsString($n, $c->title . $c->body);
    }

    public function test_a_small_fall_and_a_rise_are_not_noted(): void
    {
        $this->chart();
        $this->entry('2026-03-01', [[10, '9000', '0'], [30, '0', '9000']]);
        $this->month('2026-04', '1000', '400', '0');
        $this->month('2026-05', '1000', '415', '0');   // 58.5%: نقطةٌ ونصف
        $a = $this->answer('margin');
        $this->assertSame([ChangeAnswer::OK, [], true], [$a->state, $a->changes, $a->judged], implode(' | ', $a->notes));
        $this->set('changes.margin_points', '1');
        $this->assertCount(1, $this->answer('margin')->changes);

        // وحسابٌ بلا نوعٍ في الدفتر قد يقلب الهامش: يُعرض ولا يُحكم به
        $this->account(99, '9900', 'بلا نوع', null);
        $this->entry('2026-05-11', [[99, '700', '0'], [10, '0', '700']]);
        $a = $this->answer('margin');
        $this->assertSame([1, false], [count($a->changes), $a->judged]);
        $this->assertStringContainsString('بلا موضعٍ', implode(' ', $a->notes));
    }

    public function test_a_month_without_its_cost_is_unknown_not_fine(): void
    {
        $this->chart();
        $this->entry('2026-03-01', [[10, '9000', '0'], [30, '0', '9000']]);
        $this->month('2026-04', '1000', '400', '0');
        $this->entry('2026-05-10', [[10, '1000', '0'], [40, '0', '1000']]);
        $a = $this->answer('margin');
        $this->assertSame([ChangeAnswer::UNKNOWN, []], [$a->state, $a->changes]);
        $this->assertStringContainsString('تكلفة', (string) $a->reason);
    }

    // ── المصروف ──

    public function test_an_unusual_expense_is_one_account_against_itself(): void
    {
        $this->ledger();
        $a = $this->answer('expense');
        $this->assertSame(ChangeAnswer::OK, $a->state, (string) $a->reason);
        // التسويقُ وحدَه: الإيجارُ كما هو، والإهلاكُ 5000 ليس مصروفاً صُرف في الشهر، والتكلفةُ في الهامش
        $this->assertCount(1, $a->changes);
        $c = $a->changes[0];
        $this->assertStringContainsString('تسويق', $c->title);
        $this->assertSame(['400.000', '100.000', '300.000'], array_values(self::facts($c)));
        $this->assertStringContainsString('300%', $c->body);
        $this->assertSame("2026-05:{$this->src->id}:61", $c->subject);

        // ورقمُه رقمُ الحساب في قائمة الدخل
        $lines = Statements::profit(Books::forCompany($this->co->id), DateRange::of('2026-05-01', '2026-05-31', 'month'))['lines'];
        $this->assertContains('400.000', self::amounts($lines, 'تسويق'));
    }

    public function test_what_comes_every_year_and_small_and_short_histories_are_left_alone(): void
    {
        $this->ledger();
        // مايو الماضي 300: ثلثا 400 وأكثر، فهو موسمُه
        DB::table('odoo_ledger_lines')->where('account_odoo_id', 61)->where('entry_day', '2025-05-20')->update(['debit' => '300']);
        $this->assertSame([], $this->answer('expense')->changes);

        // زيادةٌ دون 5% من مصروف الشهر لا تُقال، ولو كانت عشرةَ أضعاف حسابها
        $this->account(62, '6200', 'قرطاسية', 'expense');
        for ($i = 0; $i < 12; $i++) $this->entry(now()->parse('2025-05-25')->addMonthsNoOverflow($i)->toDateString(), [[62, '2', '0'], [10, '0', '2']]);
        $this->entry('2026-05-25', [[62, '20', '0'], [10, '0', '20']]);
        $this->assertSame([], $this->answer('expense')->changes);

        // وسبعةُ أشهرٍ لا تقول ما المعتاد
        DB::table('odoo_ledger_lines')->where('entry_day', '<', '2025-10-01')->delete();
        $a = $this->answer('expense');
        $this->assertSame(ChangeAnswer::UNKNOWN, $a->state);
        $this->assertStringContainsString('8', (string) $a->reason);
    }

    public function test_only_the_heaviest_five_are_listed_and_the_rest_counted(): void
    {
        $this->ledger();
        foreach (range(1, 6) as $k) {
            $this->account(80 + $k, "68{$k}0", "حساب {$k}", 'expense');
            for ($i = 0; $i < 12; $i++) $this->entry(now()->parse('2025-05-25')->addMonthsNoOverflow($i)->toDateString(), [[80 + $k, '10', '0'], [10, '0', '10']]);
            $this->entry('2026-05-25', [[80 + $k, (string) (500 + $k), '0'], [10, '0', (string) (500 + $k)]]);
        }
        $a = $this->answer('expense');
        $this->assertCount(5, $a->changes);
        $this->assertStringContainsString('حساب 6', $a->changes[0]->title);
        $this->assertStringContainsString('عددُها 2', implode(' ', $a->notes));
    }

    // ── الدفعة الكبيرة ──

    public function test_payments_are_looked_at_only_once_the_owner_writes_a_limit(): void
    {
        $this->ledger();
        $this->payments();
        $a = $this->answer('large_payment');
        $this->assertSame([ChangeAnswer::IDLE, []], [$a->state, $a->changes]);

        PaymentLimit::set($this->owner, $this->co->id, '3000');
        $a = $this->answer('large_payment');
        $this->assertSame(ChangeAnswer::OK, $a->state, (string) $a->reason);
        $this->assertSame(['PAY-B', 'PAY-A'], array_map(fn ($c) => preg_match('/PAY-\w/', $c->body, $m) ? $m[0] : null, $a->changes));
        $c = $a->changes[1];
        $this->assertSame('3000.000', self::facts($c)['المبلغ']);
        $this->assertSame('3000.000', self::facts($c)['الحدُّ الذي كتبه المالك']);
        foreach ($a->changes as $x) foreach (['3000', '5000', 'الواحة'] as $n) $this->assertStringNotContainsString($n, $x->title . $x->body);

        // وهي من «التحصيل» نفسِه: مجموعُ ما بلغ الحدَّ فيه
        $of = Receipts::documents(Books::forCompany($this->co->id), DateRange::of('2026-05-16', '2026-06-14', 'days'), 1);
        $this->assertSame(2, collect($of?->items())->filter(fn ($r) => \Brick\Math\BigDecimal::of($r['amount'])->isGreaterThanOrEqualTo(3000))->count());
    }

    public function test_a_payment_in_another_currency_is_measured_at_its_day_or_said_unmeasured(): void
    {
        $this->ledger();
        $this->payment('2026-06-08', '12000', ['name' => 'PAY-USD', 'currency_code' => 'USD']);
        $this->payment('2026-01-05', '1');
        PaymentLimit::set($this->owner, $this->co->id, '3000');
        $a = $this->answer('large_payment');
        $this->assertSame([[], false], [$a->changes, $a->judged]);
        $this->assertStringContainsString('عددُها 1', implode(' ', $a->notes));

        $this->rate('USD', 'KWD', '0.3', '2026-06-08');
        $a = $this->answer('large_payment');
        $this->assertTrue($a->judged);
        $this->assertSame(['12000.00', '3000.000', '3600.000'], array_slice(array_values(self::facts($a->changes[0])), 0, 3));
    }

    public function test_the_limit_is_the_owners_and_an_amount(): void
    {
        $u = $this->reader([$this->co->id], self::everything());
        foreach ([fn () => PaymentLimit::set($u, $this->co->id, '10')] as $try) {
            try {
                $try();
                $this->fail('كتب الحدَّ غيرُ المالك');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        foreach (['0', '-5', 'ألف', '10.12345'] as $bad) {
            try {
                PaymentLimit::set($this->owner, $this->co->id, $bad);
                $this->fail("قُبل الحدُّ «{$bad}»");
            } catch (ValidationException) {
                $this->assertSame(0, PaymentWatchLimit::query()->count());
            }
        }
        PaymentLimit::set($this->owner, $this->co->id, '2500.5');
        $this->assertSame(['amount' => '2500.500', 'currency' => 'KWD'], PaymentLimit::told($this->co->id));
        $this->assertSame(1, DB::table('audits')->where('action', PaymentLimit::AUDIT_SET)->count());
        PaymentLimit::set($this->owner, $this->co->id, '');
        $this->assertNull(PaymentLimit::told($this->co->id));
    }

    /** في آخر ثلاثين يوماً: اثنتان بلغتا 3000، وثالثةٌ دونها، وتحويلٌ وصادرةٌ وملغاةٌ لا تُحسب */
    private function payments(): void
    {
        $this->partner(7, 'شركة الواحة');
        $this->payment('2026-01-05', '9000', ['name' => 'PAY-OLD']);
        $this->payment('2026-06-01', '3000', ['name' => 'PAY-A']);
        $this->payment('2026-06-10', '5000', ['name' => 'PAY-B']);
        $this->payment('2026-06-11', '2999.999', ['name' => 'PAY-C']);
        $this->payment('2026-06-12', '8000', ['name' => 'PAY-T', 'internal_transfer' => true]);
        $this->payment('2026-06-12', '8000', ['name' => 'PAY-O', 'direction' => 'outbound', 'party' => 'supplier']);
        $this->payment('2026-06-12', '8000', ['name' => 'PAY-D', 'state' => 'draft']);
    }

    // ── الأنصبة ──

    public function test_a_customer_with_its_branches_is_one_share_and_equals_the_sales_screen(): void
    {
        $this->selling();
        $a = $this->answer('customer_share');
        $this->assertSame(ChangeAnswer::OK, $a->state, (string) $a->reason);
        // الواحةُ بفرعها 600 من 1000، وبيتُ الضيافة 400. وقبلها الواحةُ 100 من 500
        $this->assertSame([['60.0', '20.0', '600.000', '1000.000'], ['40.0', '80.0', '400.000', '1000.000']], array_map(fn ($c) => array_values(self::facts($c)), $a->changes));
        $this->assertSame(['high', 'high'], array_column(array_map(fn ($c) => ['s' => $c->severity], $a->changes), 's'));
        $this->assertStringContainsString('شركة الواحة', $a->changes[0]->title);

        $s = SalesMetrics::compare($this->owner, $this->q('2026-03-01', '2026-05-31', 'customer', MetricRegistry::INVOICED));
        $rows = self::rows($s->toArray());
        $this->assertSame(['600.000', '400.000', '1000.000'], [$rows['شركة الواحة'][0], $rows['بيت الضيافة'][0], $s->current]);
    }

    public function test_a_product_share_and_its_threshold(): void
    {
        $this->selling();
        $a = $this->answer('product_share');
        $this->assertCount(1, $a->changes);
        $this->assertSame(['70.0', '20.0'], array_slice(array_values(self::facts($a->changes[0])), 0, 2));
        $this->assertStringContainsString('مولّد', $a->changes[0]->title);
        $this->set('changes.product_share_pct', '71');
        $this->assertSame([], $this->answer('product_share')->changes);
    }

    public function test_the_nameless_share_is_a_note_and_a_missing_rate_is_unknown(): void
    {
        $this->customer(9, 'بيت الضيافة');
        $this->invoice('2025-12-01', '10', [], ['partner_odoo_id' => 9]);
        $this->invoice('2026-04-01', '900', [], ['partner_odoo_id' => null]);
        $this->invoice('2026-04-02', '100', [], ['partner_odoo_id' => 9]);
        $a = $this->answer('customer_share');
        $this->assertSame([ChangeAnswer::OK, []], [$a->state, $a->changes]);
        $this->assertStringContainsString('90.0%', implode(' ', $a->notes));

        $this->invoice('2026-04-03', '50', [], ['partner_odoo_id' => 9, 'currency_code' => 'USD']);
        $this->assertSame(ChangeAnswer::UNKNOWN, $this->answer('customer_share')->state);
    }

    // ── المشتريات ──

    public function test_the_same_product_from_the_same_supplier_costs_more(): void
    {
        $this->buying();
        $a = $this->answer('supplier_price');
        $this->assertSame(ChangeAnswer::OK, $a->state, (string) $a->reason);
        // 501: من 10 إلى 12 على عشرين قطعة = 40. و502 لم يتغيّر، ومتوسّطُ الصنف من المورّدين معاً لا يُقال
        $this->assertCount(1, $a->changes);
        $this->assertSame(['12.000', '10.000', '20.0', '20', '40.000'], array_values(self::facts($a->changes[0])));
        $this->assertSame("{$this->src->connection_id}:501:1:KWD", $a->changes[0]->subject);
        $this->assertStringContainsString('ما تدفعه', $a->changes[0]->title);
        $this->assertStringNotContainsString('رفع المورّد', $a->changes[0]->title . $a->changes[0]->body);
    }

    public function test_boxes_and_pieces_are_compared_in_one_unit_or_not_at_all(): void
    {
        $this->customer(501, 'مصنع الشرق');
        $this->product(1, 'مولّد');
        foreach ([[1, 'قطعة', 'unit', '1'], [2, 'صندوق 12', 'unit', '12'], [3, 'كيلو', 'weight', '1']] as [$id, $name, $family, $size]) {
            DB::table('odoo_uoms')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_id' => $id, 'name' => $name, 'family' => $family, 'size' => $size]);
        }
        DB::table('odoo_products')->where('odoo_id', 1)->update(['uom_odoo_id' => 1]);
        $this->bought('2026-01-15', 501, [[1, '12', '120', ['uom_odoo_id' => 1]]]);
        $this->bought('2026-04-15', 501, [[1, '1', '120', ['uom_odoo_id' => 2]]]);   // صندوقٌ بمئةٍ وعشرين = عشرةٌ للقطعة
        $this->assertSame([], $this->answer('supplier_price')->changes);

        $this->bought('2026-04-20', 501, [[1, '5', '900', ['uom_odoo_id' => 3]]]);
        $a = $this->answer('supplier_price');
        $this->assertSame([], $a->changes);
        $this->assertStringContainsString('لا معاملَ بينهما', implode(' ', $a->notes));
    }

    public function test_free_lines_drafts_and_removed_orders_do_not_move_the_price(): void
    {
        $this->buying();
        $this->bought('2026-04-01', 501, [[1, '1000', '0']]);
        $this->bought('2026-04-02', 501, [[1, '1', '99999']], ['state' => 'draft']);
        $this->bought('2026-04-03', 501, [[1, '1', '99999']], ['removed_at' => '2026-04-04 00:00:00']);
        $this->assertSame(['12.000', '10.000'], array_slice(array_values(self::facts($this->answer('supplier_price')->changes[0])), 0, 2));
    }

    public function test_a_supplier_share_by_order_amounts(): void
    {
        $this->buying();
        // والمستوردُ يبدأ في منتصف يناير: لا يُقال كم كان نصيبُه
        $this->assertNull(self::facts($this->answer('supplier_share')->changes[0])['نصيبُه في الثلاثة التي قبلها']);
        $this->bought('2025-11-01', 502, [[1, '1', '11']]);
        $a = $this->answer('supplier_share');
        // مارس–مايو: 501 مئتان وأربعون من 350 = 68.6%. وقبلها 100 من 210
        $this->assertCount(1, $a->changes);
        $this->assertSame(['68.6', '47.6', '240.000', '350.000'], array_values(self::facts($a->changes[0])));
    }

    // ── ما لا يُعرف ──

    public function test_a_source_that_stopped_is_unknown_everywhere(): void
    {
        $this->ledger();
        $this->selling();
        $this->buying();
        PaymentLimit::set($this->owner, $this->co->id, '1');
        $this->synced($this->src, '2026-05-20 20:59:59');
        $this->booksOn(throughUtc: '2026-05-20 20:59:59');
        $this->supplied(throughUtc: '2026-05-20 20:59:59');
        foreach (['margin', 'expense', 'customer_share', 'product_share', 'supplier_price', 'supplier_share'] as $what) {
            $a = $this->answer($what);
            $this->assertSame([ChangeAnswer::UNKNOWN, [], false], [$a->state, $a->changes, $a->judged], $what);
            $this->assertNotEmpty($a->reason, $what);
        }
    }

    public function test_the_first_days_of_a_month_still_judge_the_month_before(): void
    {
        $this->ledger();
        $this->travelTo('2026-06-04 10:00:00');   // مايو لم تستقرّ قيودُه بعد: يُحكم على أبريل
        $this->booksOn(throughUtc: '2026-06-04 06:00:00');
        $this->assertSame('2026-04-01', $this->answer('margin')->period?->from());
        $this->travelTo('2027-01-03 10:00:00');
        $this->assertSame(['2026-11-01', '2026-11-30'], [\App\Support\Insights\Changes\ChangeScope::settledMonth()->from(), \App\Support\Insights\Changes\ChangeScope::settledMonth()->to()]);
        $this->travelTo('2027-01-06 10:00:00');
        $this->assertSame('2026-12-01', \App\Support\Insights\Changes\ChangeScope::settledMonth()->from());
        [$now, $before] = \App\Support\Insights\Changes\ChangeScope::threeMonths();
        $this->assertSame(['2026-10-01', '2026-12-31', '2026-07-01', '2026-09-30'], [$now->from(), $now->to(), $before->from(), $before->to()]);
    }

    /** @param array<int, mixed> $lines @return list<string> مبالغُ سطرٍ باسمه أينما كان في القائمة */
    private static function amounts(array $lines, string $name): array
    {
        $out = [];
        array_walk_recursive($lines, function ($v) use (&$out) {
            $out[] = $v;
        });

        return array_map('strval', $out);
    }
}
