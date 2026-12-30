<?php

namespace Tests\Feature\Planning;

use App\Models\PlanningCashFloor;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Metrics\Planning\Levers;
use App\Support\Metrics\Unavailable;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CashAheadTest extends PlanningCase
{
    private function weeks(array $r, string $line = 'recorded'): array
    {
        return array_column($r['weeks'], $line);
    }

    /** اثنتا عشرةَ فاتورةً سُدّدت كلُّها بعد استحقاقها بعشرة أيّام */
    private function habit(int $late = 10, int $partner = 7, int $n = 12): void
    {
        for ($i = 0; $i < $n; $i++) {
            $day = date('Y-m-d', strtotime('2025-06-01 UTC') + 86400 * 20 * $i);
            $due = date('Y-m-d', strtotime($day . ' UTC') + 86400 * 30);
            $this->bill($day, $due, '10', date('Y-m-d', strtotime($due . ' UTC') + 86400 * $late), $partner);
        }
    }

    /**
     * على الورق: النقدُ 1120 (ألفُ رأس المال و12 × 10). تُحصَّل 500 تستحقّ 15 سبتمبر يومَ 25 (أسبوع 3)، وتُدفع 300 متأخّرةٌ في اليوم
     * الأوّل، وراتبُ 400 يومَ 28 من كلِّ شهر، واشتراكُ 50 يومَ 12 من كلِّ شهر.
     */
    public function test_the_thirteen_weeks_match_paper(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '1000', '0'], [8, '0', '1000']]);
        $this->habit();
        $this->bill('2026-08-16', '2026-09-15', '500');
        $this->bill('2026-07-01', '2026-08-01', '300', null, 501, true);
        $this->payrollRun('2026-09', '2026-09-28', '400');
        $this->subscriptionRow('بريد', '2026-08-12', '50');

        $r = CashAhead::for($this->planner(), $this->co->id)->run();
        $this->assertSame(['ok', '2026-09-09', '1120.000', null], [$r['state'], $r['as_of'], $r['opening'], $r['floor']]);
        $this->assertSame('2026-09-10', $r['weeks'][0]['from']);
        // 1: −300 −50 · 3 (24–30 سبتمبر): +500 −400 · 5 (8–14 أكتوبر): −50 · 7 (22–28 أكتوبر): −400 · 10 (12–18 نوفمبر): −50 · 12 (26 نوفمبر–2 ديسمبر): −400
        $this->assertSame(['770.000', '770.000', '870.000', '870.000', '820.000', '820.000', '420.000', '420.000', '420.000', '370.000', '370.000', '-30.000', '-30.000'], $this->weeks($r));
        $this->assertSame(['770.000', '-30.000'], [$r['weeks'][2]['lowest'], $r['weeks'][11]['lowest']], 'أسبوعُ 24–30 سبتمبر يبدأ بـ770 ثم يدخل 500 ويخرج 400');
        $this->assertSame(['day' => '2026-11-28', 'week' => 12], $r['recorded']['below'], 'بلا حدٍّ مكتوبٍ يُقاس على الصفر');
        $this->assertSame(['day' => '2026-11-28', 'amount' => '-30.000'], $r['recorded']['lowest']);
        $this->assertNull($r['expected'], 'لا إيرادَ يكفي للتوقع، فلا خطَّ ثانياً');
        $this->assertStringContainsString('لا نتوقع بعد', (string) $r['expected_reason']);
        $this->assertNotContains('sales', array_column($r['basis'], 'key'));

        PlanningCashFloor::create(['company_id' => $this->co->id, 'amount' => '400', 'currency' => 'KWD', 'set_by' => $this->owner->id]);
        $this->assertSame(['day' => '2026-11-12', 'week' => 10], CashAhead::forCompany($this->co->id)->run()['recorded']['below']);
    }

    public function test_a_zero_trial_is_the_plain_answer_letter_by_letter_and_each_lever_moves_what_it_says(): void
    {
        $this->chart();
        $this->entry('2024-01-01', [[1, '9000', '0'], [8, '0', '9000']]);
        // ثلاثون شهراً: فاتورةٌ 1000 يومَ 10 تُسدَّد بعد استحقاقها بخمسة أيّام، وتكلفتُها 600 تُدفع في يومها، ومصروفٌ 100
        for ($i = 0; $i < 30; $i++) {
            $m = \App\Support\Metrics\Planning\History::shift('2024-03', $i);
            $due = date('Y-m-d', strtotime($m . '-10 UTC') + 86400 * 20);
            $paid = date('Y-m-d', strtotime($due . ' UTC') + 86400 * 5);
            $this->bill($m . '-10', $due, '1000', $paid <= '2026-09-09' ? $paid : null);
            $this->bill($m . '-10', $m . '-10', '600', $m . '-10', 501, true);
            $this->entry($m . '-20', [[6, '100', '0'], [1, '0', '100']]);
            $this->entry($m . '-28', [[7, '33', '0'], [8, '0', '33']]);
        }
        $c = CashAhead::for($this->planner(), $this->co->id);
        $base = $c->run();
        $this->assertSame('ok', $base['state']);
        $this->assertNotNull($base['expected'], (string) $base['expected_reason']);
        $this->assertSame(json_encode($base), json_encode($c->run(Levers::from(['sales' => '0', 'price' => '', 'delay' => 0, 'expense' => '0.000']))));
        $this->assertSame(json_encode($base), json_encode(CashAhead::for($this->planner(), $this->co->id)->run()));

        $flow = fn (array $r, string $part) => array_reduce($r['weeks'], fn ($s, $w) => $s->plus($w['parts'][$part]), BigDecimal::zero());
        // ما سيُباع من الغد: 91 يوماً، تُحصَّل بعد 25 يوماً: 66 يوماً منها داخلَ الأفق
        $sale = $c->run(Levers::from(['sales' => '10']));
        $price = $c->run(Levers::from(['price' => '10']));
        foreach (['sales' => [$sale, $price], 'cost' => [$sale]] as $part => $rs) foreach ($rs as $r) {
            $this->assertEqualsWithDelta((float) (string) $flow($base, $part) * 1.1, (float) (string) $flow($r, $part), 0.02, $part);
        }
        $this->assertTrue($flow($base, 'cost')->isEqualTo($flow($price, 'cost')), 'السعرُ لا يحرّك التكلفة');
        $this->assertSame($this->weeks($base), $this->weeks($sale), 'المسجَّلُ لا تحرّكه المبيعاتُ القادمة');
        // الإهلاكُ لا يخرج به نقد: المعتادُ 100 لا 133، والأفقُ 21 يوماً من سبتمبر وشهران و9 أيّام
        $this->assertEqualsWithDelta(-100 * (21 / 30 + 2 + 9 / 31), (float) (string) $flow($base, 'expense'), 0.02);
        // ما سيُباع: 1000 في سبتمبر وأكتوبر ونوفمبر و9 أيّامٍ من ديسمبر، تكلفتُه 60% تُدفع في يومه؛ ويُحصَّل بعد 25 يوماً فلا يدخل إلا ما بيع حتى 14 نوفمبر
        $this->assertEqualsWithDelta(-0.6 * 1000 * (3 + 9 / 31), (float) (string) $flow($base, 'cost'), 0.02);
        $this->assertEqualsWithDelta(1000 * (2 + 14 / 30), (float) (string) $flow($base, 'sales'), 0.02);

        $late = $c->run(Levers::from(['delay' => 30]));
        $this->assertTrue($flow($late, 'receivable')->isEqualTo($flow($base, 'receivable')));
        $this->assertLessThan((float) $base['expected']['end'], (float) $late['expected']['end']);
        $new = $c->run(Levers::from(['expense' => '250.5']));
        $this->assertSame('-751.500', Money::of($flow($new, 'trial'), 'KWD')->toString(), '10 سبتمبر وأكتوبر ونوفمبر، والرابعةُ بعد الأفق بيوم');
        $this->assertSame('-250.500', Money::of($flow($c->run(Levers::from(['expense' => '250.5', 'once' => '1'])), 'trial'), 'KWD')->toString());
        foreach ($base['weeks'] as $w) $this->assertTrue($w['low'] <= $w['expected'] || (float) $w['low'] <= (float) $w['expected']);
        // المكوّناتُ تصنع الرصيد
        $sum = BigDecimal::of($base['opening']);
        foreach ($base['weeks'] as $w) foreach ($w['parts'] as $v) $sum = $sum->plus($v);
        $this->assertEqualsWithDelta((float) $base['expected']['end'], (float) (string) $sum, 0.06);
    }

    public function test_a_customer_is_dated_by_their_own_habit_and_what_was_never_paid_so_late_is_not_counted(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '1000', '0'], [8, '0', '1000']]);
        $this->habit(10, 7);
        $this->habit(40, 8, 6);
        $this->bill('2026-08-16', '2026-09-15', '100', null, 7);   // 25 سبتمبر
        $this->bill('2026-08-16', '2026-09-15', '200', null, 8);   // 25 أكتوبر: أسبوع 7
        $this->bill('2026-01-01', '2026-02-01', '999', null, 9);   // تأخّر 220 يوماً، ولم يُسدَّد مثلُه قطّ
        $r = CashAhead::forCompany($this->co->id)->run();
        $by = array_map(fn ($w) => $w['parts']['receivable'], $r['weeks']);
        $this->assertSame(['100.000', '200.000'], [$by[2], $by[6]]);
        $this->assertSame(['amount' => '999.000', 'documents' => 1], $r['stuck']);
        $this->assertStringContainsString('999.000', implode(' ', $r['notes']));
    }

    /** رصيدُ طرفٍ لم يُطابَق يُنقص ما عليه هو، لا ما على غيره */
    public function test_an_unapplied_payment_reduces_its_own_customer_only(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '1000', '0'], [8, '0', '1000']]);
        $this->habit();
        $this->bill('2026-08-16', '2026-09-15', '100', null, 7);
        $this->bill('2026-08-16', '2026-09-15', '100', null, 8);
        $this->entry('2026-09-01', [[2, '0', '150'], [1, '150', '0']], ['partner_odoo_id' => 7]);
        $r = CashAhead::forCompany($this->co->id)->run();
        $this->assertSame('100.000', $r['weeks'][2]['parts']['receivable']);
        $this->assertStringContainsString('50.000', implode(' ', $r['notes']), 'ما بقي للعميل يُقال');
    }

    public function test_a_commitment_already_billed_in_odoo_or_written_twice_in_hub_is_counted_once(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '1000', '0'], [8, '0', '1000']]);
        $this->bill('2026-09-01', '2026-09-20', '75', null, 501, true);
        $this->subscriptionRow('استضافة الخوادم', '2026-09-18', '75', 'سنوي');
        $this->subscriptionRow('تصميم', '2026-09-22', '30', 'سنوي');
        $this->recurringRow('اشتراك تصميم', '2026-09-23', '30', 'سنوي');
        $r = CashAhead::forCompany($this->co->id)->run();
        $this->assertSame('895.000', $r['recorded']['end']);
        $this->assertSame(['استضافة الخوادم'], array_column($r['same'], 'name'));
        $this->assertSame(['اشتراك تصميم'], array_column($r['twice'], 'name'));
    }

    private function recurringRow(string $name, string $next, string $amount, string $cycle = 'شهري'): void
    {
        DB::table('recurring_docs')->insert(['id' => (string) Str::uuid(), 'name' => $name, 'kind' => 'مصروف', 'amount' => $amount, 'currency' => 'KWD', 'cycle' => $cycle, 'next' => $next, 'company_id' => $this->co->id, 'status' => 'مفعّل', 'auto_post' => false,
            'version' => 1, 'archived' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    /** اسمٌ من حرفين داخلَ اسمٍ آخر ليس هو، ومتكرّرٌ واقفٌ منذ سنةٍ لا تُجمع كلُّ مواعيده في الغد */
    public function test_a_short_name_is_not_a_match_and_a_stalled_schedule_is_not_a_pile(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '1000', '0'], [8, '0', '1000']]);
        $this->subscriptionRow('TV', '2026-09-22', '30', 'سنوي');
        $this->recurringRow('Apple TV', '2026-09-23', '30', 'سنوي');
        $this->recurringRow('مواقف', '2025-09-20', '5');
        $r = CashAhead::forCompany($this->co->id)->run();
        $this->assertSame([], $r['twice']);
        // 20 أغسطس لم يمضِ عليه شهر، ثم سبتمبر وأكتوبر ونوفمبر: أربعةُ مواعيد. وما قبلها أحدَ عشر
        $this->assertSame(['-30.000', '-20.000'], [$this->part($r, 'subs'), Money::of(BigDecimal::of($this->part($r, 'recur'))->plus('30'), 'KWD')->toString()]);
        $this->assertStringContainsString('مضى عليها أكثرُ من شهر (11)', implode(' ', $r['gaps']));
    }

    /** التزامُ عقدٍ علينا يُحسب بعملة عقده إن لم تُكتب له عملة، وما في عقد العميل لا يُحسب خارجاً */
    public function test_a_contracts_obligation_takes_its_currency_and_a_customers_contract_is_left_out(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '1000', '0'], [8, '0', '1000']]);
        $this->rate('USD', 'KWD', '0.300', '2026-09-01');
        $stamp = ['version' => 1, 'archived' => false, 'created_at' => now(), 'updated_at' => now()];
        $contract = function (string $type, ?string $currency) use ($stamp): string {
            DB::table('contracts')->insert($stamp + ['id' => $id = (string) Str::uuid(), 'title' => 'عقد ' . $type, 'type' => $type, 'value' => '900', 'currency' => $currency, 'status' => 'ساري', 'company_id' => $this->co->id]);

            return $id;
        };
        $owes = fn (string $contract, string $due, string $amount, ?string $currency = null) => DB::table('contract_obligations')->insert(array_diff_key($stamp, ['archived' => 1]) + ['id' => (string) Str::uuid(), 'title' => 'دفعة', 'contract_id' => $contract, 'due' => $due, 'amount' => $amount, 'currency' => $currency, 'status' => 'قائم', 'company_id' => $this->co->id]);
        $owes($rent = $contract('عقد مورد', 'دولار'), '2026-10-01', '100');
        $owes($rent, '2026-11-01', '50', 'د.ك');
        $owes($contract('عقد عميل', 'د.ك'), '2026-10-01', '700');
        $r = CashAhead::forCompany($this->co->id)->run();
        $this->assertSame('-80.000', $this->part($r, 'obligations'));
        $this->assertStringNotContainsString('ولم تُسجَّل دفعاتُه', implode(' ', $r['gaps']));
        $contract('عقد مورد', 'د.ك');
        $this->assertStringContainsString('ولم تُسجَّل دفعاتُه', implode(' ', CashAhead::forCompany($this->co->id)->run()['gaps']));
    }

    /** @param array<string, mixed> $r */
    private function part(array $r, string $part): string
    {
        return Money::of(array_reduce($r['weeks'], fn (BigDecimal $c, array $w) => $c->plus($w['parts'][$part]), BigDecimal::zero()), 'KWD')->toString();
    }

    public function test_what_cannot_be_counted_is_named_not_zeroed(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '1000', '0'], [8, '0', '1000'], [9, '0', '20'], [1, '20', '0']]);
        $this->subscriptionRow('بلا قيمة', '2026-09-18', null);
        $this->subscriptionRow('بالدولار', '2026-09-18', '10', currency: 'دولار');
        $r = CashAhead::forCompany($this->co->id)->run();
        $all = implode(' ', [...$r['gaps'], ...$r['notes']]);
        foreach (['بلا قيمةٍ', 'بالدولار', 'لا مسيّرَ رواتبٍ', '20.000'] as $word) $this->assertStringContainsString($word, $all);
        $this->rate('USD', 'KWD', '0.300', '2026-09-01');
        $this->assertSame('-3.000', CashAhead::forCompany($this->co->id)->run()['weeks'][1]['parts']['subs']);
    }

    /** من نقصه مكوّنٌ واحدٌ لا يرى شيئاً: الفرقُ بين رصيدين يكشف الراتب */
    public function test_whoever_lacks_one_part_sees_none_of_it(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '777123', '0'], [8, '0', '777123']]);
        $this->payrollRun('2026-09', '2026-09-28', '654321');
        $can = self::fullMatrix();
        $this->assertSame('ok', CashAhead::for($this->planner(), $this->co->id)->run()['state']);
        foreach ([[array_diff_key($can, ['payroll' => 1]), Unavailable::NOT_PERMITTED], [array_diff_key($can, ['subs' => 1]), Unavailable::NOT_PERMITTED], [array_merge($can, ['banks' => ['v' => 1]]), Unavailable::CASH_HIDDEN],
            [array_diff_key($can, ['entries' => 1]), Unavailable::NOT_PERMITTED]] as [$matrix, $why]) {
            $r = CashAhead::for($this->planner(matrix: $matrix), $this->co->id)->run();
            $this->assertSame($why, $r['state']);
            $this->assertStringNotContainsString('777123', $j = json_encode($r));
            $this->assertStringNotContainsString('654321', $j);
        }
        // وحقلٌ مخفيٌّ من الوحدة كالوحدة كلِّها: المبلغُ يكشفه الفرق، والاسمُ تكشفه قائمةُ الالتزامات
        foreach (['payroll' => ['total', 'name'], 'subs' => ['amount', 'service'], 'recur' => ['amount', 'name'], 'obligations' => ['amount', 'title']] as $module => $fields) {
            foreach ($fields as $field) {
                $r = CashAhead::for($this->reader([$this->co->id], $can, ['field_rules' => [$module => [$field => 'hide']]]), $this->co->id)->run();
                $this->assertSame([Unavailable::NOT_PERMITTED, []], [$r['state'], $r['items']], "{$module}.{$field}");
            }
        }
        $other = $this->company('شركة باء');
        $this->assertSame(Unavailable::NO_BOOKS, CashAhead::for($this->planner($other), $this->co->id)->run()['state']);
    }

    public function test_levers_refuse_what_is_not_a_number_and_what_is_out_of_reach(): void
    {
        foreach ([['sales' => 'كثير'], ['price' => '91'], ['delay' => '-1'], ['delay' => '2.5'], ['delay' => '91'], ['expense' => '-5'], ['expense' => ['x']], ['sales' => '1e5']] as $in) {
            try {
                Levers::from($in);
                $this->fail('قُبل ' . json_encode($in));
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        $this->assertSame(['sales' => '-10', 'price' => '2.5', 'delay' => 30, 'expense' => '1500', 'once' => false], Levers::from(['sales' => '−١٠٪', 'price' => '2.50', 'delay' => '30', 'expense' => '1,500.000'])->toArray());
    }

    /** ما أُغلق كلُّه بإشعارٍ لم يُدفع، وما أُغلق بعضُه بإشعارٍ وبعضُه بنقدٍ دُفع، والمسدَّدُ بعضُه ما زال مفتوحاً */
    public function test_a_credit_note_is_not_a_payment(): void
    {
        $this->chart();
        $close = function (string $day, array $parts) {
            [$own] = $this->entry('2026-01-01', [[2, '100', '0', ['due_day' => '2026-02-01']], [4, '0', '100']], ['partner_odoo_id' => 7, 'move_type' => 'out_invoice']);
            foreach ($parts as [$amount, $type]) {
                [$other] = $this->entry($day, [[2, '0', $amount], [$type === 'entry' ? 1 : 4, $amount, '0']], ['partner_odoo_id' => 7, 'move_type' => $type]);
                $this->reconcile($own, $other, $amount, $day);
            }
        };
        $close('2026-02-11', [['100', 'entry']]);
        $close('2026-02-21', [['60', 'out_refund'], ['40', 'entry']]);
        $close('2026-03-01', [['100', 'out_refund']]);
        $close('2026-03-05', [['99.999', 'entry']]);
        $b = \App\Support\Metrics\Books\Books::forCompany($this->co->id);
        $s = \App\Support\Metrics\Planning\Settling::read($b, 'receivable', '2026-09-09', []);
        $this->assertSame([10 => 1, 20 => 1], (fn () => $this->paid[''])->call($s));
    }

    /** حساباتٌ وعملاءُ بالأرقام نفسِها في شركتين: لكلٍّ نقدُه وعملتُه وعادةُ سداده */
    public function test_two_companies_with_the_same_account_and_partner_ids_keep_their_own_cash(): void
    {
        $other = $this->company('شركة باء');
        $src = $this->source($other, 'USD');
        $this->synced($src, '2026-09-09 20:59:59', '2023-01-01');
        $this->plan($other);
        $this->story('5000');
        $alone = CashAhead::forCompany($this->co->id)->run();
        \Illuminate\Support\Facades\Cache::flush();
        $this->story('90000', $src, $other);
        foreach (['odoo_ledger_lines', 'odoo_sales_orders', 'odoo_sales_order_lines'] as $t) DB::table($t)->where('odoo_company_id', $src->id)->update(['currency_code' => 'USD']);
        $this->assertSame(json_encode($alone), json_encode(CashAhead::forCompany($this->co->id)->run()));
        $b = CashAhead::forCompany($other->id)->run();
        $this->assertSame(['KWD', 'USD'], [$alone['currency'], $b['currency']]);
        $this->assertSame('85000', (string) BigDecimal::of($b['opening'])->minus($alone['opening'])->strippedOfTrailingZeros());
        $this->assertSame('cash_hidden', CashAhead::for($this->planner(matrix: array_merge(self::fullMatrix(), ['banks' => ['v' => 1]])), $this->co->id)->run()['state']);
        $this->assertNotSame('ok', CashAhead::for($this->planner(), $other->id)->run()['state'], 'شركةٌ ليست له');
    }

    /** الرسمُ والجدولُ من خطٍّ واحد، ولا يخرج الرقمُ من مداه في أيّ يوم */
    public function test_the_daily_line_ends_each_week_where_the_table_does_and_stays_in_its_range(): void
    {
        $this->story('5000');
        $r = CashAhead::forCompany($this->co->id)->run();
        $this->assertCount(91, $r['days']);
        foreach ($r['weeks'] as $i => $w) {
            $d = $r['days'][$i * 7 + 6];
            $this->assertSame([$w['to'], $w['expected'], $w['low'], $w['high'], $w['lowest']], [$d['day'], $d['value'], $d['low'], $d['high'], (string) BigDecimal::min(...array_column(array_slice($r['days'], $i * 7, 7), 'value'))]);
        }
        $this->assertSame($r['expected']['lowest']['amount'], (string) BigDecimal::min(...array_column($r['weeks'], 'lowest')), 'أدنى نقطةٍ في العنوان تُقرأ في الجدول');
        foreach ($r['days'] as $d) $this->assertTrue(bccomp($d['low'], $d['value'], 3) <= 0 && bccomp($d['value'], $d['high'], 3) <= 0, $d['day']);
        $this->assertSame($r['expected']['lowest']['amount'], (string) BigDecimal::min(...array_column($r['days'], 'value')));
    }
}
