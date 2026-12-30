<?php

namespace Tests\Feature\Planning;

use App\Models\RecurringDoc;
use App\Support\Metrics\Planning\CashAhead;
use App\Support\Metrics\Planning\Commitments;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** التزامُ Hub وأثرُه في الدفاتر: لا يُعدّ مرّتين، ولا يسقط بلا كلمة. أوّلُ يومٍ قادم 10 سبتمبر، وآخرُه 9 ديسمبر */
class BookedTest extends PlanningCase
{
    private function capital(): void
    {
        $this->chart();
        $this->entry('2025-01-01', [[1, '10000', '0'], [8, '0', '10000']]);
    }

    /** @return array<string, mixed> */
    private function cash(): array
    {
        Cache::flush();
        $r = CashAhead::forCompany($this->co->id)->run();
        $this->assertSame('ok', $r['state'], (string) $r['reason']);

        return $r;
    }

    /** @param array<string, mixed> $x */
    private function obligation(string $title, string $due, string $amount, array $x = [], array $contract = []): string
    {
        $stamp = ['version' => 1, 'created_at' => now(), 'updated_at' => now()];
        $c = $x['contract_id'] ?? null;
        if ($c === null) DB::table('contracts')->insert($contract + $stamp + ['id' => $c = (string) Str::uuid(), 'title' => 'عقد', 'type' => 'عقد مورد', 'value' => $amount, 'currency' => 'د.ك', 'status' => 'ساري', 'company_id' => $this->co->id, 'archived' => false]);
        DB::table('contract_obligations')->insert($x + $stamp + ['id' => (string) Str::uuid(), 'title' => $title, 'contract_id' => $c, 'due' => $due, 'amount' => $amount, 'currency' => 'د.ك', 'status' => 'قائم', 'company_id' => $this->co->id]);

        return $c;
    }

    private function clearing(int $id = 10, bool $matches = true): void
    {
        $this->account($id, '10' . $id, 'دفعاتٌ معلّقة ' . $id, 'asset_current');
        DB::table('odoo_accounts')->where('odoo_id', $id)->update(['reconcile' => $matches]);
    }

    private static function said(array $r): string
    {
        return implode(' ', [...$r['gaps'], ...$r['notes']]);
    }

    /**
     * إيجارٌ 400 حلّ في 8 سبتمبر، وبعده ثلاثة. أيّاً كان وجهُ وصوله إلى الدفاتر فالرصيدُ بعد 13 أسبوعاً واحد: 10000 − 4 × 400.
     */
    public function test_however_a_rent_reaches_the_books_the_end_is_the_same(): void
    {
        $this->capital();
        $this->clearing();
        $this->clearing(12, false);
        DB::table('odoo_journals')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'odoo_id' => 5, 'name' => 'البنك', 'type' => 'bank', 'suspense_account_odoo_id' => 12]);
        $this->recurringRow('إيجار المخزن', '2026-09-08', '400');
        $who = ['partner_odoo_id' => 501];
        $bill = fn (string $due = '2026-09-08') => $this->entry('2026-09-01', [[3, '0', '400', ['due_day' => $due]], [6, '400', '0']], $who + ['move_type' => 'in_invoice'])[0];
        $pay = function (string $amount, int $from = 1, ?int $of = null) use ($who): void {
            [$line] = $this->entry('2026-09-08', [[3, $amount, '0'], [$from, '0', $amount]], $who);
            if ($of !== null) $this->reconcile($line, $of, $amount, '2026-09-08');
        };
        $ways = [
            'لم يصل' => fn () => null,
            'خرج من البنك مباشرةً' => fn () => $this->entry('2026-09-07', [[6, '400', '0'], [1, '0', '400']]),
            'خرج من البنك ولم يُطابَق كشفُه' => fn () => $this->entry('2026-09-08', [[12, '400', '0', ['journal_odoo_id' => 5]], [1, '0', '400', ['journal_odoo_id' => 5]]]),
            'فاتورةٌ قائمة' => fn () => $bill(),
            'فاتورةٌ بأجل شهر' => fn () => $bill('2026-10-01'),
            'فاتورةٌ سُدّد بعضُها' => fn () => $pay('150', 1, $bill()),
            'فاتورةٌ سُدّدت' => fn () => $pay('400', 1, $bill()),
            'فاتورةٌ سُدّدت بشيكٍ لم يُصرف' => fn () => $pay('400', 10, $bill()),
            'دفعةٌ للمورّد بلا فاتورة' => fn () => $pay('400'),
            'شيكٌ للمورّد بلا فاتورة' => fn () => $pay('400', 10),
        ];
        foreach ($ways as $how => $do) {
            DB::beginTransaction();
            $do();
            $r = $this->cash();
            DB::rollBack();
            $this->assertSame('8400.000', $r['recorded']['end'], $how);
            $this->assertSame($how === 'لم يصل' ? [] : [['إيجار المخزن', '2026-09-08']], array_map(fn (array $x) => [$x['name'], $x['day']], $r['same']), $how);
        }
    }

    /** قيدٌ واحدٌ أثرٌ لالتزامٍ واحد، ويُعرض اسمُه ويومُه ليُتحقَّق منه */
    public function test_one_document_answers_for_one_commitment_and_is_shown(): void
    {
        $this->capital();
        $this->subscriptionRow('بريد', '2026-09-20', '75', 'سنوي');
        $this->subscriptionRow('تخزين', '2026-09-22', '75', 'سنوي');
        $this->entry('2026-09-05', [[3, '0', '75', ['due_day' => '2026-09-21']], [5, '75', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice', 'move_name' => 'BILL/2026/0007']);
        $r = $this->cash();
        $this->assertSame('9850.000', $r['recorded']['end'], 'الفاتورةُ 75، والآخرُ 75');
        $this->assertSame([['name' => 'بريد', 'day' => '2026-09-20', 'amount' => '75.000', 'document' => 'BILL/2026/0007', 'document_day' => '2026-09-05']], array_map(fn (array $x) => ['name' => $x['name'], 'day' => $x['day'], 'amount' => $x['amount'], 'document' => $x['document'], 'document_day' => $x['document_day']], $r['same']));
    }

    /** من يقرأ يرى القيدَ الذي أُخذ أثراً ليتحقّق منه، وما مضى موعدُه بيومه هو لا باليوم الذي حُسب فيه */
    public function test_the_screen_shows_the_document_and_the_written_date(): void
    {
        $this->capital();
        $this->recurringRow('إيجار المخزن', '2026-10-01', '400', x: ['meta' => json_encode([Commitments::PASSED_ON => '2026-09-01'])]);
        $this->subscriptionRow('بريد', '2026-09-20', '75', 'سنوي');
        $this->entry('2026-09-05', [[3, '0', '75', ['due_day' => '2026-09-21']], [5, '75', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice', 'move_name' => 'BILL/2026/0007']);
        $u = $this->planner();
        $html = (string) preg_replace('/\s+/u', ' ', strip_tags((string) $this->actingAs($u)->get(route('companyoutlook.index', ['company' => $this->co->id]))->assertOk()->getContent()));
        $this->assertStringContainsString('إيجار المخزنمضى موعدُه، فحُسب في أوّل يوم2026-09-01400.000', $html);
        $this->assertStringContainsString('بريد2026-09-2075.000BILL/2026/00072026-09-05', $html);
    }

    /** ما دُفع من اشتراكٍ قُدّم موعدُه لا يُؤخذ أثراً لاشتراكٍ آخر بمبلغه */
    public function test_a_payment_belongs_to_the_nearest_date_even_if_that_date_was_moved_on(): void
    {
        $this->capital();
        $this->subscriptionRow('بريد', '2026-10-05', '75');
        $this->entry('2026-09-05', [[6, '75', '0'], [1, '0', '75']]);
        $this->subscriptionRow('رخصة', '2026-09-12', '75', 'سنوي');
        $this->assertSame('9625.000', $this->cash()['recorded']['end'], '10000 − 75 خرجت − الرخصةُ 75 − البريدُ في أكتوبر ونوفمبر وديسمبر');
    }

    /** بعملتين مختلفتين يُقبل فارقُ سعرٍ حتى 5%، وبالعملة نفسِها المبلغُ بعينه */
    public function test_a_rate_may_drift_but_the_same_currency_must_match_exactly(): void
    {
        $this->capital();
        $this->rate('USD', 'KWD', '0.300', '2026-09-01');
        $this->subscriptionRow('AWS', '2026-09-18', '100', 'سنوي', true, null, 'دولار');   // 30.000
        $bill = fn (string $kwd, array $x = []) => $this->entry('2026-09-05', [[3, '0', $kwd, $x + ['due_day' => '2026-09-20']], [5, $kwd, '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']);
        foreach ([['31.500', [], '9968.500'], ['31.600', [], '9938.400'], ['33.000', ['document_currency' => 'USD', 'document_amount' => '-100'], '9967.000'], ['30.300', ['document_currency' => 'USD', 'document_amount' => '-101'], '9939.700']] as [$kwd, $x, $end]) {
            DB::beginTransaction();
            $bill($kwd, $x);
            $this->assertSame($end, $this->cash()['recorded']['end'], $kwd . json_encode($x));
            DB::rollBack();
        }
    }

    public function test_a_payroll_paid_in_the_books_but_not_marked_in_hub_is_not_owed_again(): void
    {
        $this->capital();
        $this->payrollRun('2026-08', '2026-09-05', '500');
        $this->entry('2026-09-05', [[9, '500', '0'], [1, '0', '500']]);   // من الرواتب المستحقّة إلى البنك
        $this->assertSame('8000.000', $this->cash()['recorded']['end'], '10000 − 500 خرجت − سبتمبر وأكتوبر ونوفمبر في 5 من الشهر التالي');
    }

    /** شهرٌ بلا مفتاحٍ يُعرف من يوم صرفه، ولا يُفترض معه راتبٌ آخر */
    public function test_a_run_with_an_unreadable_month_is_not_projected_twice(): void
    {
        $this->capital();
        $this->payrollRun('2026-08', '2026-08-28', '500', 'مدفوع');
        $id = $this->payrollRun('2026-09', '2026-09-28', '500');
        DB::table('payroll_runs')->where('id', $id)->update(['month' => 'سبتمبر', 'month_key' => null]);
        $this->assertSame('8500.000', $this->cash()['recorded']['end'], 'سبتمبر وأكتوبر ونوفمبر');
    }

    /** البدايةُ نقدُ الدفاتر: ما مضى موعدُه ولا أثرَ له لم يخرج منها. يُنتظر عشرةَ أيّام، ثم يُقال ولا يُحسب */
    public function test_a_passed_date_without_a_trace_is_counted_while_near_then_only_said(): void
    {
        $this->capital();
        $id = $this->recurringRow('إيجار المخزن', '2026-10-01', '400', x: ['meta' => json_encode([Commitments::PASSED_ON => '2026-09-01'])]);
        $r = $this->cash();
        $this->assertSame(['8400.000', '2026-09-10', '2026-09-01'], [$r['recorded']['end'], $r['items'][0]['day'], $r['items'][0]['on']], 'سبتمبر في أوّل يوم، ثم أكتوبر ونوفمبر وديسمبر');
        $this->assertStringContainsString('فحُسبت في أوّل يوم: «إيجار المخزن» (2026-09-01)', self::said($r));

        DB::table('recurring_docs')->where('id', $id)->update(['next' => '2026-09-28', 'meta' => json_encode([Commitments::PASSED_ON => '2026-08-28'])]);
        $r = $this->cash();
        $this->assertSame('8800.000', $r['recorded']['end'], 'ثلاثةٌ قادمة، وما مضى عليه 13 يوماً لا يُحسب');
        $this->assertStringContainsString('فلم تُحسب: «إيجار المخزن» (2026-08-28)', self::said($r));

        $this->entry('2026-08-30', [[6, '400', '0'], [1, '0', '400']]);
        $r = $this->cash();
        $this->assertSame('8400.000', $r['recorded']['end'], 'دُفع: خرج 400، وبقيت الثلاثة');
        $this->assertStringNotContainsString('إيجار المخزن', self::said($r));
    }

    /** العملُ اليوميُّ يكتب اليومَ الذي تجاوزه، ولا يمسّ غيرَه ممّا في السجلّ */
    public function test_the_daily_run_keeps_the_date_it_moved_past(): void
    {
        $manual = $this->recurringRow('إيجار', '2026-07-08', '400', x: ['meta' => json_encode(['files' => ['att_id' => 'عقد.pdf']])]);
        $auto = $this->recurringRow('ماء', '2026-09-10', '10', x: ['auto_post' => true]);
        $this->artisan('hub:automation')->assertExitCode(0);
        $a = RecurringDoc::findOrFail($manual);
        $b = RecurringDoc::findOrFail($auto);
        $this->assertSame(['2026-10-08', '2026-09-08', 'عقد.pdf'], [$a->next->toDateString(), $a->meta[Commitments::PASSED_ON], $a->meta['files']['att_id']]);
        $this->assertSame(['2026-10-10', '2026-09-10'], [$b->next->toDateString(), $b->meta[Commitments::PASSED_ON]]);
        $this->artisan('hub:automation', ['--dry' => true])->assertExitCode(0);
        $this->assertSame('2026-09-08', RecurringDoc::findOrFail($manual)->meta[Commitments::PASSED_ON]);
    }

    // ── الطريقُ إلى البنك ──

    /** الشيكُ خرج من الذمم ولم يخرج من النقد، وتحويلُ العميل عكسُه. والقديمُ يُقال. والسلفةُ والبضاعةُ في الطريق ليست منه */
    public function test_what_is_between_the_books_and_the_bank_counts_in_both_directions(): void
    {
        $this->capital();
        $this->clearing();
        $try = function (callable $do): array {
            DB::beginTransaction();
            $do();
            $r = $this->cash();
            DB::rollBack();

            return $r;
        };
        $collected = function (string $day): void {
            [$own] = $this->entry('2026-07-01', [[2, '500', '0', ['due_day' => '2026-07-31']], [4, '0', '500']], ['partner_odoo_id' => 7, 'move_type' => 'out_invoice']);
            [$got] = $this->entry($day, [[2, '0', '500'], [10, '500', '0']], ['partner_odoo_id' => 7]);
            $this->reconcile($own, $got, '500', $day);
        };
        $r = $try(fn () => $collected('2026-09-08'));
        $this->assertSame(['10000.000', '10500.000', '500.000'], [$r['opening'], $r['recorded']['end'], $r['weeks'][0]['parts']['transit']]);
        $r = $try(fn () => $collected('2026-08-10'));
        $this->assertSame('10000.000', $r['recorded']['end'], 'ثلاثون يوماً تبدأ من 11 أغسطس');
        $this->assertStringContainsString('داخلٌ 500.000', self::said($r));
        $this->assertSame('9800.000', $try(fn () => $this->entry('2026-09-08', [[10, '200', '0'], [1, '0', '200']]))['recorded']['end'], 'سلفةُ موظّفٍ خرجت من البنك ولا تعود إليه');
        $this->assertSame('9700.000', $try(fn () => $this->entry('2026-09-08', [[3, '0', '300', ['due_day' => '2026-10-08']], [10, '300', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']))['recorded']['end'], 'بضاعةٌ وصلت فاتورتُها: علينا 300 لا غير');
        $r = $try(function () {
            [$own] = $this->entry('2026-09-01', [[3, '0', '300'], [5, '300', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']);
            [$pay] = $this->entry('2026-09-02', [[3, '300', '0'], [10, '0', '300']], ['partner_odoo_id' => 501]);
            $this->reconcile($pay, $own, '300', '2026-09-02');
            [$cleared] = $this->entry('2026-09-04', [[10, '300', '0'], [1, '0', '300']]);
            $this->reconcile($cleared, DB::table('odoo_ledger_lines')->where('account_odoo_id', 10)->where('credit', 300)->value('odoo_id'), '300', '2026-09-04');
        });
        $this->assertSame(['9700.000', '9700.000'], [$r['opening'], $r['recorded']['end']], 'شيكٌ صُرف: لا يبقى في الطريق شيء');
    }

    /** ما في كشف البنك بلا مقابلٍ في الدفاتر يُقال: قد يكون سداداً ما زال محسوباً قادماً */
    public function test_unmatched_bank_statement_lines_are_said(): void
    {
        $this->capital();
        $this->account(12, '112', 'تعليق', 'asset_current');
        DB::table('odoo_journals')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'odoo_id' => 5, 'name' => 'البنك', 'type' => 'bank', 'suspense_account_odoo_id' => 12]);
        $this->entry('2026-09-07', [[1, '321', '0'], [12, '0', '321']], ['journal_odoo_id' => 5]);
        $r = $this->cash();
        $this->assertSame('10321.000', $r['recorded']['end']);
        $this->assertStringContainsString('داخلٌ 321.000', self::said($r));
    }

    // ── المصروفُ المعتاد ──

    /** المعتادُ بلا ما نعرفه باسمه: تأمينٌ دُفع في أبريل لا يُنتظر في الخريف، وإيجارٌ ربعيٌّ لا يُعدّ باسمه وفي المتوسط */
    public function test_the_usual_expense_leaves_out_what_hub_already_dates(): void
    {
        $this->story('50000');
        $end = fn () => $this->cash()['expected']['end'];
        $minus = fn (string $a, string $b) => (string) BigDecimal::of($b)->minus($a)->toScale(3);
        $plain = $end();
        $this->entry('2026-04-15', [[6, '240', '0'], [1, '0', '240']]);
        $this->assertNotSame('-240.000', $minus($plain, $end()), 'بلا علمٍ به يدخل المتوسطَ ويُنتظر');
        $this->subscriptionRow('تأمين', '2027-04-15', '240', 'سنوي');
        $this->assertSame('-240.000', $minus($plain, $insured = $end()), 'خرج ما دُفع، ولا يُنتظر قبل أبريل القادم');

        foreach (['2026-04-05', '2026-07-05'] as $day) $this->entry($day, [[6, '90', '0'], [1, '0', '90']]);
        $this->recurringRow('إيجار المخزن', '2026-10-05', '90', 'ربع سنوي');
        $this->assertSame('-270.000', $minus($insured, $end()), 'خرج 180 فيما مضى، ويأتي 90 مرّةً في أكتوبر');
    }

    /** دفعاتٌ متساويةٌ لعقدٍ واحد مصروفٌ معتاد، والدفعةُ الوحيدةُ قد تكون شراءَ أصل: لا تمحو المعتاد */
    public function test_equal_instalments_are_usual_and_a_lone_one_is_not(): void
    {
        $this->story('50000');
        $end = fn () => BigDecimal::of($this->cash()['expected']['end']);
        $plain = $end();
        $this->obligation('شراء جهاز', '2026-06-10', '5000', ['status' => 'مكتمل']);
        $this->assertTrue($end()->isEqualTo($plain));
        $c = $this->obligation('إيجار', '2026-07-10', '60', ['status' => 'مكتمل']);
        $this->obligation('إيجار', '2026-08-10', '60', ['status' => 'مكتمل', 'contract_id' => $c]);
        $this->obligation('إيجار', '2026-10-10', '60', ['contract_id' => $c]);
        // المعتادُ (600 − 120) ÷ 6 = 80 بدل 100، في 21 يوماً من سبتمبر وشهرين و9 أيّام: +20 × 2.9903، و−60
        $this->assertEqualsWithDelta(20 * (21 / 30 + 2 + 9 / 31) - 60, (float) (string) $end()->minus($plain), 0.02);
    }

    // ── ما كُتب في Hub ──

    public function test_a_repeating_obligation_runs_until_its_contract_ends(): void
    {
        $this->capital();
        $this->obligation('صيانة', '2026-09-20', '50', ['every_months' => 1], ['date_end' => '2026-10-31', 'renewal' => 'يدوي']);
        $this->assertSame('9900.000', $this->cash()['recorded']['end'], 'سبتمبر وأكتوبر، ثم ينتهي العقد');
        DB::table('contracts')->update(['renewal' => 'تلقائي']);
        $this->assertSame('9850.000', $this->cash()['recorded']['end']);
        DB::table('contract_obligations')->update(['status' => 'مكتمل', 'due' => '2026-08-20']);
        $this->assertSame('9850.000', $this->cash()['recorded']['end'], 'أُنجزت دورةُ أغسطس، والثلاثُ القادمةُ باقية');
        DB::table('contract_obligations')->update(['status' => 'ملغي']);
        $this->assertSame('10000.000', $this->cash()['recorded']['end']);
    }

    /** إيجاران بمبلغٍ واحدٍ ويومٍ واحد لمكانين: كلاهما يُحسب ويُقال. وإيجارُ المكان الواحد في وحدتين مرّة */
    public function test_two_rents_of_one_amount_are_told_apart_by_name(): void
    {
        $this->capital();
        $this->obligation('الدفعة الأولى', '2026-10-01', '400', [], ['title' => 'عقد إيجار المخزن']);
        $this->recurringRow('إيجار المكتب', '2026-10-01', '400', 'سنوي');
        $r = $this->cash();
        $this->assertSame(['9200.000', []], [$r['recorded']['end'], $r['twice']]);
        $this->assertStringContainsString('فحُسب كلاهما: «الدفعة الأولى» و«إيجار المكتب»', self::said($r));
        $this->recurringRow('الإيجار السنوي للمخزن', '2026-10-02', '400', 'سنوي');
        $r = $this->cash();
        $this->assertSame(['9200.000', ['الإيجار السنوي للمخزن']], [$r['recorded']['end'], array_column($r['twice'], 'name')]);
    }

    /** أثرٌ في دفتر شركةٍ أخرى على الحساب نفسِه وبالأرقام نفسِها ليس أثراً هنا */
    public function test_another_companys_books_answer_for_nothing_here(): void
    {
        $this->capital();
        $other = $this->company('شركة باء');
        $src = $this->source($other, 'KWD', 2, $this->src->connection_id);
        $this->synced($src, '2026-09-09 20:59:59', null);
        $this->plan($other);
        $this->chart($other, $src);
        DB::table('odoo_accounts')->where('odoo_company_id', $src->id)->whereNot('odoo_id', 1)->update(['reconcile' => true]);
        $this->subscriptionRow('استضافة', '2026-09-12', '75', 'سنوي');
        $x = ['partner_odoo_id' => 501];
        $this->entry('2026-09-07', [[3, '0', '75'], [5, '75', '0']], $x + ['move_type' => 'in_invoice'], $src);
        $this->entry('2026-09-08', [[6, '75', '0'], [1, '0', '75']], [], $src);
        $this->entry('2026-09-08', [[3, '75', '0'], [1, '0', '75']], $x, $src);
        $r = $this->cash();
        $this->assertSame(['9925.000', []], [$r['recorded']['end'], $r['same']]);
    }

    /** بضاعةٌ بمبلغ الراتب، صدرت قبله بأسبوع: فاتورةُ مورّدٍ ليست راتباً ولو قرُبت */
    public function test_a_suppliers_bill_near_payday_is_not_the_payroll(): void
    {
        $this->capital();
        $this->payrollRun('2026-09', '2026-09-12', '500');
        $this->entry('2026-09-05', [[3, '0', '500', ['due_day' => '2026-10-05']], [5, '500', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']);
        $r = $this->cash();
        $this->assertSame(['8000.000', []], [$r['recorded']['end'], $r['same']], '10000 − 500 للبضاعة − رواتبُ سبتمبر وأكتوبر ونوفمبر');
    }

    /** اشتراكٌ يبدأ هذا الشهر: لا موعدَ له قبله يأخذ فاتورةَ الشهر الماضي، وليست له */
    public function test_last_months_bill_is_not_the_first_date_of_a_new_subscription(): void
    {
        $this->capital();
        $this->subscriptionRow('بريد', '2026-09-12', '75');
        DB::table('subscriptions')->update(['date_start' => '2026-09-12']);
        $this->entry('2026-08-13', [[3, '0', '75', ['due_day' => '2026-09-12']], [5, '75', '0']], ['partner_odoo_id' => 501, 'move_type' => 'in_invoice']);
        $this->assertSame('9700.000', $this->cash()['recorded']['end'], '10000 − 75 فاتورةُ أغسطس − سبتمبر وأكتوبر ونوفمبر');
    }

    /** ما كُتب في Hub بلا ضريبةٍ وجاءت فاتورتُه بها هو نفسُه. وما ساوى القيدَ كلَّه أولى به */
    public function test_a_bill_with_tax_answers_for_an_amount_written_without_it(): void
    {
        $this->capital();
        $this->recurringRow('إيجار المخزن', '2026-09-08', '400');
        $bill = ['partner_odoo_id' => 501, 'move_type' => 'in_invoice'];
        $taxed = [[6, '400', '0'], [9, '20', '0']];
        $try = function (array $lines, array $x = []): array {
            DB::beginTransaction();
            $this->entry('2026-09-05', $lines, $x);
            $r = $this->cash();
            DB::rollBack();

            return [$r['recorded']['end'], array_column($r['same'], 'name')];
        };
        $this->assertSame(['8380.000', ['إيجار المخزن']], $try([[3, '0', '420'], ...$taxed], $bill), '10000 − 420 − 3 × 400');
        $this->assertSame(['8380.000', ['إيجار المخزن']], $try([...$taxed, [1, '0', '420']]), 'خرج من البنك بلا فاتورة');
        $this->assertSame(['7980.000', []], $try([[3, '0', '420'], [6, '420', '0']], $bill), 'لا ضريبةَ فيها، فليست له');
        $this->assertSame(['7980.000', []], $try([[3, '0', '420'], [6, '20', '0'], [9, '400', '0']], $bill), 'ما على حسابٍ متداولٍ لا يُعدّ ثمناً');

        $this->subscriptionRow('تأمين', '2026-09-12', '420', 'سنوي');
        $this->assertSame(['7980.000', ['تأمين']], $try([[3, '0', '420'], ...$taxed], $bill), '10000 − 420 − 4 × 400');
        DB::table('subscriptions')->delete();
        DB::table('recurring_docs')->delete();

        $this->rate('USD', 'KWD', '0.300', '2026-09-01');
        $this->subscriptionRow('AWS', '2026-09-12', '100', 'سنوي', true, null, 'دولار');
        $usd = fn (string $v) => ['document_currency' => 'USD', 'document_amount' => $v];
        $this->assertSame(['9965.500', ['AWS']], $try([[3, '0', '34.500', $usd('-115')], [6, '30', '0', $usd('100')], [9, '4.500', '0', $usd('15')]], $bill), 'فاتورةٌ بالدولار بضريبة 15٪');
    }

    /** ما سُجّل في Hub مدفوعاً ولا قيدَ له في الدفاتر لا يُحسب، ويُقال: فقد لا يكون قُيّد بعد */
    public function test_what_hub_calls_paid_but_the_books_do_not_show_is_said(): void
    {
        $this->capital();
        $this->payrollRun('2026-08', '2026-09-05', '500', 'مدفوع');
        $this->obligation('قسط السيارة', '2026-09-03', '90', ['status' => 'مكتمل']);
        $this->obligation('قسطٌ أقدم', '2026-08-20', '90', ['status' => 'مكتمل']);
        $r = $this->cash();
        $this->assertSame('8500.000', $r['recorded']['end'], 'رواتبُ سبتمبر وأكتوبر ونوفمبر وحدَها');
        $this->assertStringContainsString('مسجَّلةٌ في Hub مدفوعةً أو مكتملة، ولا قيدَ بمبلغها في الدفاتر، فلم تُحسب: «قسط السيارة» (2026-09-03)، «رواتب 2026-08» (2026-09-05). إن', self::said($r));
        $this->entry('2026-09-06', [[9, '500', '0'], [1, '0', '500']]);
        $this->entry('2026-09-02', [[6, '90', '0'], [1, '0', '90']]);
        $this->assertStringNotContainsString('مسجَّلةٌ في Hub مدفوعةً', self::said($this->cash()));
    }

    /** ما دُفع لالتزامٍ اكتمل ليس أثراً لغيره بمبلغه */
    public function test_a_finished_obligation_keeps_its_own_entry(): void
    {
        $this->capital();
        $this->obligation('قسط السيارة', '2026-09-03', '90', ['status' => 'مكتمل']);
        $this->entry('2026-09-03', [[6, '90', '0'], [1, '0', '90']]);
        $this->subscriptionRow('رخصة', '2026-09-12', '90', 'سنوي');
        $this->assertSame('9820.000', $this->cash()['recorded']['end'], '10000 − 90 خرجت − 90 للرخصة');
    }
}
