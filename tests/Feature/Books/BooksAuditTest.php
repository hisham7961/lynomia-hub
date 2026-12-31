<?php

namespace Tests\Feature\Books;

use App\Models\HubNotification;
use App\Models\Task;
use App\Models\User;
use App\Support\Insights\Books\Audit\AuditCatalogue;
use App\Support\Insights\Books\Audit\BooksAudit;
use App\Support\Insights\Books\Audit\BooksFindings;
use App\Support\Insights\Books\Audit\FindingDecision;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Metrics\Books\Books;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** تدقيقُ الدفاتر: ما يجده كلُّ فحصٍ وما لا يجده، وهويّةُ الملاحظة، وقرارُ الإنسان، ومن يقرأ */
class BooksAuditTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private const MOBILE = '/api/mobile/v1/ops/books/audit';

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chart();
        $this->account(15, '1500', 'حساب وسيط للبنك', 'asset_current');
        DB::table('odoo_accounts')->where('odoo_id', 15)->update(['reconcile' => true]);
        foreach ([[1, 'مبيعات', 'sale'], [2, 'مشتريات', 'purchase'], [3, 'قيود متنوّعة', 'general'], [5, 'البنك', 'bank']] as [$id, $name, $type]) {
            DB::table('odoo_journals')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'odoo_id' => $id, 'name' => $name, 'type' => $type]);
        }
        $this->partner(7, 'عميل سين');
        $this->partner(8, 'مورّد صاد');
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $this->co->id, true, 'تجربة');
        // أوّلُ مستندٍ مستوردٍ سليم: مجموعُه يوافق جزأيه، وقيدُه في شهره
        DB::table('odoo_invoices')->where('name', 'أوّلُ مستند')->update(['amount_untaxed' => '1', 'amount_total' => '1', 'amount_residual' => '1', 'payment_state' => 'not_paid']);
        $this->clerk = $this->reader([$this->co->id], $this->clerkMatrix());
    }

    /** يقرأ الدفترَ كاملاً ويحرّر القيودَ ويفتح المهام */
    private function clerkMatrix(array $x = []): array
    {
        return array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1, 'e' => 1], 'tasks' => ['v' => 1, 'a' => 1]], $x);
    }

    private function audit(): array
    {
        return BooksAudit::run($this->co->id);
    }

    /** فاتورةُ عميلٍ وقيدُها وبندُها: كلُّ أرقامها متّفقة. @param array<string, mixed> $x @return int رقمُها في أودو */
    private function sale(string $day, string $net, string $tax = '0', array $x = [], ?string $entryDay = null, array $lines = []): int
    {
        $total = (string) ((float) $net + (float) $tax);
        $x += ['amount_tax' => $tax, 'amount_total' => $total, 'amount_residual' => $total, 'payment_state' => 'not_paid', 'rate_to_company' => '1'];
        $id = $this->invoice($day, $net, $lines === [] ? [[1, $net]] : $lines, $x);
        $move = (int) DB::table('odoo_invoices')->where('id', $id)->value('odoo_id');
        $back = ($x['move_type'] ?? '') === 'out_refund';
        $this->entry($entryDay ?? $day, [[12, $back ? '0' : $total, $back ? $total : '0', ['partner_odoo_id' => $x['partner_odoo_id'] ?? 7]], [40, $back ? $net : '0', $back ? '0' : $net], [21, $back ? $tax : '0', $back ? '0' : $tax]],
            ['move_odoo_id' => $move, 'move_name' => $x['name'] ?? "INV{$move}", 'move_type' => $x['move_type'] ?? 'out_invoice', 'journal_odoo_id' => 1]);

        return $move;
    }

    /** @return list<array{0: string, 1: string}> [الشرط، المرجع] ممّا هو قائمٌ في فحص */
    private function found(string $check): array
    {
        return DB::table('books_findings')->where('check_key', $check)->whereNull('gone_at')->orderBy('found_as')->orderBy('reference')->get()->map(fn ($f) => [$f->found_as, $f->reference])->all();
    }

    private function one(string $check): object
    {
        $all = DB::table('books_findings')->where('check_key', $check)->get();
        $this->assertCount(1, $all, $check);

        return $all[0];
    }

    private function answered(string $check, string $from = '2026-01-01'): array
    {
        $c = DB::table('books_checks')->where('check_key', $check)->where('from_day', 'like', $from . '%')->first();

        return $c === null ? [] : [$c->status, (int) $c->affected];
    }

    // ── ما يجده كلُّ فحص ──

    public function test_consistent_books_have_nothing_to_note_and_what_was_not_there_is_not_called_clean(): void
    {
        $this->sale('2026-05-02', '100', '5');
        $this->audit();
        $this->assertSame([], DB::table('books_findings')->get()->map(fn ($f) => $f->check_key . ' ' . $f->reference . ' ' . $f->facts)->all());
        foreach (['entries_balance', 'document_totals', 'payment_status', 'revenue_agreement', 'cutoff'] as $k) $this->assertSame(['clean', 0], $this->answered($k), $k);
        $this->assertSame(['not_checked', 0], $this->answered('credit_notes'), 'لا مرتجعَ في السنة: ليس «سليماً»');
        $this->assertSame(['not_checked', 0], $this->answered('exchange_rates'));
    }

    public function test_documents_that_disagree_with_themselves_are_named(): void
    {
        $this->sale('2026-05-02', '100', '5', ['name' => 'OK-1'], null, [[1, '60.001'], [1, '40.001']]);   // تقريبُ بندين
        $this->sale('2026-05-03', '100', '5', ['name' => 'BAD-SUM', 'amount_total' => '110', 'amount_residual' => '110']);
        $this->sale('2026-05-04', '100', '0', ['name' => 'BAD-LINES'], null, [[1, '60'], [1, '30']]);
        $this->sale('2026-05-05', '20', '0', ['name' => 'PAID-LEFT', 'payment_state' => 'paid', 'amount_residual' => '4']);
        $this->sale('2026-05-06', '20', '0', ['name' => 'OPEN-NONE', 'payment_state' => 'not_paid', 'amount_residual' => '0']);
        $this->sale('2026-04-30', '20', '0', ['name' => 'TWO-MONTHS'], '2026-05-01');
        $this->audit();
        $this->assertSame([['lines_differ', 'BAD-LINES'], ['parts_differ', 'BAD-SUM']], $this->found('document_totals'));
        $this->assertSame([['open_without_balance', 'OPEN-NONE'], ['paid_with_balance', 'PAID-LEFT']], $this->found('payment_status'));
        $this->assertSame([['two_months', 'TWO-MONTHS']], $this->found('cutoff'));
        // قيدُها في مايو وفاتورتُها في أبريل: الشهران لا يوافقان المفوتر، بالمبلغ نفسِه
        $this->assertSame([['month_differs', '2026-04'], ['month_differs', '2026-05']], $this->found('revenue_agreement'));
        $this->assertEqualsCanonicalizing(['20.000000', '20.000000'], DB::table('books_findings')->where('check_key', 'revenue_agreement')->pluck('amount')->map(fn ($v) => (string) \Brick\Math\BigDecimal::of((string) $v)->toScale(6))->all());
    }

    public function test_credit_notes_answer_for_their_originals(): void
    {
        $inv = $this->sale('2026-05-02', '100', '0', ['name' => 'INV-A']);
        $back = fn (string $name, string $net, array $x = []) => $this->sale('2026-05-10', $net, '0', $x + ['name' => $name, 'move_type' => 'out_refund', 'reversed_odoo_id' => $inv]);
        $back('RET-1', '60');
        $this->audit();
        $this->assertSame([], $this->found('credit_notes'));
        $back('RET-2', '70');
        $back('RET-ALONE', '5', ['reversed_odoo_id' => null]);
        $back('RET-OTHER', '1', ['partner_odoo_id' => 8, 'reversed_odoo_id' => $other = $this->sale('2026-05-03', '9', '0', ['name' => 'INV-B'])]);
        $gone = $this->sale('2026-05-04', '30', '0', ['name' => 'INV-C']);
        $back('RET-GONE', '30', ['reversed_odoo_id' => $gone]);
        DB::table('odoo_invoices')->where('odoo_id', $gone)->update(['removed_at' => now()]);
        $back('RET-OLD', '2', ['reversed_odoo_id' => 555]);   // أصلُه ليس عندنا: لا يُحكم عليه
        $this->audit();
        $this->assertSame([['beyond_original', 'RET-2'], ['no_original', 'RET-ALONE'], ['original_removed', 'RET-GONE'], ['other_party', 'RET-OTHER']], $this->found('credit_notes'));
        $this->assertStringContainsString('عددُها 1', (string) DB::table('books_checks')->where('check_key', 'credit_notes')->where('from_day', 'like', '2026%')->value('notes'));
        $this->assertNotSame($inv, $other);
        // جهةُ اتصالٍ من الشركة نفسِها ليست عميلاً آخر
        DB::table('odoo_partners')->where('odoo_id', 8)->update(['commercial_odoo_id' => 7]);
        $this->audit();
        $this->assertNotContains(['other_party', 'RET-OTHER'], $this->found('credit_notes'));
    }

    public function test_entries_are_checked_for_balance_dates_drafts_numbers_and_hand_typing(): void
    {
        $gen = fn (string $name, string $day, string $v, array $x = []) => $this->entry($day, [[60, $v, '0'], [30, '0', $v]], $x + ['move_name' => $name, 'journal_odoo_id' => 3]);
        for ($i = 1; $i <= 20; $i++) $gen(sprintf('MISC/2026/%04d', $i), '2026-03-' . sprintf('%02d', $i), (string) (100 + $i));
        $gen('MISC/2026/0021', '2026-04-01', '5000');            // كبيرٌ وصحيح
        $gen('MISC/2026/0025', '2026-04-02', '77');              // قبله ٢٢–٢٤، والـ٢٣ ملغى
        $gen('MISC/2026/0023', '2026-04-02', '1', ['state' => 'cancel']);
        $gen('MISC/2026/0026', '2026-04-03', '78');
        $gen('MISC/2026/0026', '2026-04-04', '79');              // الرقمُ لقيدين
        $gen('LATE', '2026-07-01', '5');                          // لم يحن
        $gen('DRAFT', '2026-05-01', '5', ['state' => 'draft']);
        $gen('DRAFT-NEW', '2026-06-14', '5', ['state' => 'draft']);
        $this->entry('2026-05-02', [[60, '50', '0'], [30, '0', '49']], ['move_name' => 'TILT', 'journal_odoo_id' => 3]);
        $this->entry('2026-05-02', [[12, '9', '0'], [40, '0', '9']], ['move_name' => 'TYPED', 'journal_odoo_id' => 1]);
        $this->audit();
        $this->assertSame([['debits_differ', 'TILT']], $this->found('entries_balance'));
        $this->assertSame([['after_today', 'LATE']], $this->found('posting_dates'));
        $this->assertSame([['still_draft', 'DRAFT']], $this->found('left_in_draft'));
        // قبل ٢٥ ينقص ٢٢ و٢٤، والملغى يحمل رقمَه (٢٣) فلا يُعدّ ناقصاً
        $this->assertSame([['numbers_missing', 'MISC/2026/0023'], ['numbers_missing', 'MISC/2026/0025'], ['used_twice', 'MISC/2026/0026']], $this->found('numbering'));
        $gaps = DB::table('books_findings')->where('found_as', 'numbers_missing')->orderBy('reference')->pluck('facts')->map(fn ($f) => array_column(json_decode((string) $f, true), 'value'))->all();
        $this->assertSame([['قيود متنوّعة', 'MISC/2026/0022', '1'], ['قيود متنوّعة', 'MISC/2026/0024', '1']], array_map(fn (array $g) => [$g[0], $g[1], end($g)], $gaps));
        $this->assertSame([['large_and_round', 'MISC/2026/0021'], ['typed_by_hand', 'TYPED']], $this->found('unusual_entries'));

        // سطرُ ذمّةٍ سُوّي منه أكثرُ من مبلغه
        [$a] = $this->entry('2026-05-05', [[12, '10', '0', ['partner_odoo_id' => 7]], [40, '0', '10']], ['move_name' => 'OVER']);
        [, $c] = $this->entry('2026-05-06', [[10, '30', '0'], [12, '0', '30', ['partner_odoo_id' => 7]]]);
        $this->reconcile($a, $c, '12', '2026-05-06');
        $this->audit();
        $this->assertSame([['settled_beyond', 'OVER']], $this->found('over_settled'));
    }

    /** الفرعُ يستعمل دفترَ يومية الأصل ويقاسمه أرقامَه: رقمٌ عند الآخر ليس ناقصاً، ودفترُ الأصل لا يُحكم عليه من فرعه */
    public function test_a_number_held_by_a_sister_company_is_not_missing(): void
    {
        $sister = $this->source($this->company('الشركة الأمّ'), 'KWD', 2, $this->src->connection_id);
        DB::table('odoo_journals')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $sister->id, 'odoo_id' => 9, 'name' => 'دفترُ الأصل', 'type' => 'general']);
        $e = fn (string $name, int $journal, ?\App\Models\Mirror\OdooCompany $s = null) => $this->entry('2026-03-05', [[60, '3', '0'], [30, '0', '3']], ['move_name' => $name, 'journal_odoo_id' => $journal], $s);
        foreach (['M/01', 'M/02', 'M/04', 'M/06'] as $n) $e($n, 3);
        $e('M/03', 3, $sister);
        foreach (['P/01', 'P/02', 'P/05'] as $n) $e($n, 9);
        $this->audit();
        $this->assertSame([['numbers_missing', 'M/06']], $this->found('numbering'), 'الثالثُ عند الأخرى، والخامسُ ناقص');
        $this->assertStringContainsString('ليست لهذه الشركة وحدَها في أودو، عددُها 1', (string) DB::table('books_checks')->where('check_key', 'numbering')->where('from_day', 'like', '2026%')->value('notes'));
    }

    public function test_payments_that_settle_nothing_and_records_entered_twice_are_named(): void
    {
        $pay = function (string $name, string $day, string $v, bool $match, array $x = []) {
            [, $l] = $this->entry($day, [[10, $v, '0'], [12, '0', $v, ['partner_odoo_id' => 7]]], ['move_name' => $name, 'journal_odoo_id' => 5]);
            $move = (int) DB::table('odoo_ledger_lines')->where('odoo_id', $l)->value('move_odoo_id');
            if ($match) $this->reconcile($this->entry($day, [[12, $v, '0', ['partner_odoo_id' => 7]], [40, '0', $v]])[0], $l, $v, $day);
            $this->payment($day, $v, $x + ['name' => $name, 'move_odoo_id' => $move, 'journal_odoo_id' => 5]);
        };
        $pay('MATCHED', '2026-05-01', '10', true);
        $pay('LOOSE', '2026-05-02', '20', false);
        $pay('NOBODY', '2026-05-03', '30', false, ['partner_odoo_id' => null]);
        $pay('MOVE', '2026-05-04', '40', false, ['internal_transfer' => true, 'partner_odoo_id' => null]);
        $pay('RECENT', '2026-06-13', '50', false);
        $pay('TWICE-1', '2026-05-20', '60', true);
        $pay('TWICE-2', '2026-05-22', '60', true);
        $pay('APART', '2026-05-28', '60', true);
        foreach (range(1, 6) as $i) $pay("DAILY-{$i}", '2026-04-0' . $i, '3', true);   // مبلغٌ معتاد
        $this->sale('2026-05-02', '70', '0', ['name' => 'INV-1']);
        $this->sale('2026-05-03', '70', '0', ['name' => 'INV-2']);
        $r1 = $this->sale('2026-05-10', '80', '0', ['name' => 'INV-3']);
        $this->sale('2026-05-11', '80', '0', ['name' => 'INV-4']);
        $this->sale('2026-05-12', '80', '0', ['name' => 'RET', 'move_type' => 'out_refund', 'reversed_odoo_id' => $r1]);
        foreach (['BILL-1' => '2026-05-02', 'BILL-2' => '2026-05-05'] as $n => $d) $this->entry($d, [[50, '90', '0'], [21, '0', '90', ['partner_odoo_id' => 8]]], ['move_name' => $n, 'move_type' => 'in_invoice', 'journal_odoo_id' => 2]);
        $this->audit();
        $this->assertSame([['no_party', 'NOBODY'], ['unmatched', 'LOOSE']], $this->found('unmatched_payments'));
        $this->assertSame([['same_bill', 'BILL-2'], ['same_document', 'INV-2'], ['same_payment', 'TWICE-2']], $this->found('duplicates'));
    }

    public function test_foreign_documents_without_a_rate_are_named(): void
    {
        $this->sale('2026-05-02', '100', '0', ['name' => 'USD-OK', 'currency_code' => 'USD', 'rate_to_company' => '0.307']);
        $this->invoice('2026-05-03', '100', [[1, '100']], ['name' => 'USD-NONE', 'currency_code' => 'USD', 'rate_to_company' => null, 'amount_total' => '100', 'amount_residual' => '100', 'payment_state' => 'not_paid']);
        $this->entry('2026-05-04', [[60, '0', '0', ['document_currency' => 'EUR', 'document_amount' => '50']], [10, '0', '0', ['document_currency' => 'EUR', 'document_amount' => '-50']]], ['move_name' => 'EUR-ZERO']);
        $this->audit();
        $this->assertSame([['document_without_rate', 'USD-NONE'], ['line_without_value', 'EUR-ZERO']], $this->found('exchange_rates'));
        $this->assertStringContainsString('لم يُعرف المفوترُ فيها', (string) DB::table('books_checks')->where('check_key', 'revenue_agreement')->where('from_day', 'like', '2026%')->value('notes'), 'شهرٌ فيه عملةٌ أخرى لا يُحكم عليه');
    }

    /** الراصدُ والتدقيقُ قاعدةٌ واحدة: ما ينبّه إليه الأوّلُ هو ما يعدّده الثاني */
    public function test_the_four_watched_rules_are_the_same_rules(): void
    {
        CompanyFeatures::set($this->owner, BooksWatch::FEATURE, $this->co->id, true, 'تجربة');
        $this->entry('2026-01-02', [[10, '100', '0'], [30, '0', '100']]);
        $this->entry('2026-01-05', [[12, '300', '0', ['due_day' => '2026-02-01', 'partner_odoo_id' => 7]], [40, '0', '300']]);
        $this->entry('2026-03-01', [[15, '30', '0'], [12, '0', '30']], ['journal_odoo_id' => 5]);
        $this->entry('2026-05-02', [[60, '1500', '0'], [10, '0', '1500']]);
        $this->entry('2026-05-03', [[60, '5', '0'], [30, '0', '4']], ['move_name' => 'TILT']);
        $watch = BooksWatch::check($this->co->id);
        $this->audit();
        foreach (AuditCatalogue::WATCHED as $check => $rule) {
            $this->assertSame('raised', $watch[$rule], $rule);
            $this->assertCount(1, $this->found($check), $check);
        }
        $this->assertStringContainsString((string) json_decode((string) $this->one('overdue')->facts, true)[0]['value'], (string) DB::table('alert_instances')->where('dedup_key', BooksWatch::key('overdue', $this->co->id))->value('title'));
        $this->assertSame('-1400.000000', (string) \Brick\Math\BigDecimal::of((string) $this->one('cash_negative')->amount)->toScale(6));
        // ما له تنبيهُه هناك لا يُنبَّه إليه مرّتين
        $body = (string) DB::table('alert_instances')->where('dedup_key', BooksAudit::key($this->co->id))->value('body');
        foreach (array_keys(AuditCatalogue::WATCHED) as $check) $this->assertStringNotContainsString(AuditCatalogue::ALL[$check]['title'], $body);
    }

    // ── هويّةُ الملاحظة ──

    public function test_a_finding_is_known_by_its_condition_and_a_decision_holds_only_for_what_was_seen(): void
    {
        $move = $this->sale('2026-05-03', '100', '5', ['name' => 'BAD', 'amount_total' => '110', 'amount_residual' => '110']);
        $this->audit();
        $this->audit();
        $f = $this->one('document_totals');
        $this->assertSame(['ok' => true, 'code' => 'saved'], array_slice(FindingDecision::decide($this->clerk, $f->id, ['decision' => 'accepted', 'reason' => 'تقريبٌ متّفقٌ عليه', 'seen' => $f->state]), 0, 2));
        $this->audit();
        $waiting = fn () => BooksFindings::waiting($this->co->id)->where('check_key', 'document_totals')->count();
        $this->assertSame(0, $waiting(), 'عاد المقبولُ بلا جديد');

        // زالت ثم عادت كما كانت: القرارُ معها
        DB::table('odoo_invoices')->where('odoo_id', $move)->update(['amount_total' => '105']);
        $this->audit();
        $this->assertNotNull($this->one('document_totals')->gone_at);
        DB::table('odoo_invoices')->where('odoo_id', $move)->update(['amount_total' => '110']);
        $this->audit();
        $this->assertSame([null, 'accepted', 0], [$this->one('document_totals')->gone_at, $this->one('document_totals')->decision, $waiting()]);

        // تبدّل مبلغُها: تعود إلى الانتظار ومعها ما قيل
        DB::table('odoo_invoices')->where('odoo_id', $move)->update(['amount_total' => '140']);
        $this->audit();
        $this->assertSame(1, $waiting());
        $this->actingAs($this->clerk)->get(route('companybooks.finding', $f->id))->assertOk()->assertSee('تقريبٌ متّفقٌ عليه')->assertSee('قرارٌ سابقٌ على السجلِّ قبل أن يتبدّل');
    }

    public function test_a_check_that_could_not_run_closes_nothing_and_says_why(): void
    {
        $this->entry('2026-05-02', [[60, '50', '0'], [30, '0', '49']], ['move_name' => 'TILT']);
        $this->audit();
        $this->assertCount(1, $this->found('entries_balance'));
        DB::table('odoo_ledger_lines')->where('move_name', 'TILT')->update(['removed_at' => now()]);
        $this->booksOn(throughUtc: '2026-06-14 09:00:00');   // لم يكتمل أمس
        $this->audit();
        $this->assertSame(['not_checked', 0], $this->answered('entries_balance'));
        $this->assertCount(1, $this->found('entries_balance'), 'فحصٌ لم يُجرَ شفى ملاحظة');
        $this->actingAs($this->clerk)->get(route('companybooks.audit'))->assertOk()->assertSee('لم يكتمل استيرادُ 2026-06-14 بعد');
        $this->booksOn(throughUtc: '2026-06-15 06:00:00');
        DB::table('odoo_sync_rejects')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'entity' => 'ledger', 'odoo_id' => 1, 'code' => 'x', 'last_tried_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->audit();
        $this->assertCount(1, $this->found('entries_balance'), 'قد يكون وصل بعضُ القيد');
        DB::table('odoo_sync_rejects')->delete();
        $this->audit();
        $this->assertSame([], $this->found('entries_balance'));
    }

    public function test_past_years_are_asked_weekly_and_the_current_ones_daily(): void
    {
        $this->entry('2023-05-02', [[60, '50', '0'], [30, '0', '49']], ['move_name' => 'OLD-TILT']);
        $this->assertSame(0, $this->audit()['left']);
        $this->assertSame([['debits_differ', 'OLD-TILT']], $this->found('entries_balance'));
        $asked = fn (string $year) => (string) DB::table('books_checks')->where('check_key', 'entries_balance')->where('from_day', 'like', "{$year}%")->value('checked_at');
        [$old, $now] = [$asked('2023'), $asked('2026')];
        $this->travel(1)->days();
        $this->booksOn(throughUtc: '2026-06-16 06:00:00');
        $this->audit();
        $this->assertSame([true, false], [$old === $asked('2023'), $now === $asked('2026')]);
        $this->travel(7)->days();
        $this->booksOn(throughUtc: '2026-06-23 06:00:00');
        $this->audit();
        $this->assertNotSame($old, $asked('2023'));
        // وما ضاق عنه الوقتُ يبقى لما بعده، ويُسأل عن شيءٍ في كلِّ تشغيل
        $r = BooksAudit::run($this->co->id, 0);
        $this->assertSame(1, $r['asked']);
        $this->assertGreaterThan(10, $r['left']);
    }

    // ── القرار ──

    public function test_the_decision_belongs_to_who_edits_entries_and_sees_all_of_it(): void
    {
        $this->sale('2026-05-03', '100', '5', ['name' => 'BAD', 'amount_total' => '110', 'amount_residual' => '110']);
        $this->audit();
        $f = $this->one('document_totals');
        $try = fn (User $u, array $x = []) => FindingDecision::decide($u, $f->id, $x + ['decision' => 'fine', 'seen' => $f->state])['code'];
        $this->assertSame('forbidden', $try($this->reader([$this->co->id], $this->booksMatrix(cash: true))), 'قارئٌ لا يحرّر القيود');
        $this->assertSame('forbidden', $try($this->reader([$this->co->id], ['clients' => ['v' => 0]] + $this->clerkMatrix())), 'لا يرى اسمَ العميل');
        $other = $this->company('شركة باء');
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $other->id, true, 'تجربة');
        $stranger = $this->reader([$other->id], $this->clerkMatrix());
        $this->assertSame('missing', $try($stranger));
        $this->actingAs($stranger)->get(route('companybooks.finding', $f->id))->assertNotFound();
        $this->actingAs($stranger)->post(route('companybooks.decide', $f->id), ['decision' => 'fine', 'seen' => $f->state])->assertNotFound();
        $this->assertNull($this->one('document_totals')->decision);

        $this->assertSame('changed', $try($this->clerk, ['seen' => 'x']));
        $this->assertSame('reason', $try($this->clerk, ['decision' => 'accepted', 'reason' => ' ']));
        $this->actingAs($this->clerk)->post(route('companybooks.decide', $f->id), ['decision' => 'accepted', 'seen' => $f->state])->assertSessionHasErrors('reason');
        $this->post(route('companybooks.decide', $f->id), ['decision' => 'fine', 'seen' => $f->state])->assertRedirect(route('companybooks.finding', $f->id));
        $this->assertSame(['fine', $this->clerk->id], [$this->one('document_totals')->decision, $this->one('document_totals')->decided_by]);
        $a = DB::table('audits')->where('action', FindingDecision::AUDIT_DECIDED)->orderByDesc('id')->first();
        $this->assertStringContainsString('BAD', (string) $a->name);
        $this->assertMaskedValueAbsent($a->name . $a->after, '110', 'لا مبلغَ في سجلِّ التدقيق');   // والمعرّفاتُ العشوائية قد تحوي «110»
        $this->get(route('companybooks.audit', ['state' => 'said']))->assertOk()->assertSee('BAD')->assertSee('السجلُّ صحيح');
        $this->post(route('companybooks.decide', $f->id), ['decision' => 'again', 'seen' => $f->state])->assertSessionHas('ok');
        $this->assertNull($this->one('document_totals')->decision);
    }

    public function test_the_feature_and_the_books_right_close_every_door(): void
    {
        $this->sale('2026-05-03', '100', '5', ['name' => 'BAD', 'amount_total' => '110', 'amount_residual' => '110']);
        $this->audit();
        $id = $this->one('document_totals')->id;
        $this->actingAs($this->reader([$this->co->id], ['fin' => ['v' => 1]]))->get(route('companybooks.audit'))->assertForbidden();
        $this->actingAs($this->clerk)->get(route('companybooks.audit'))->assertOk()->assertSee('BAD');
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $this->co->id, false, 'إيقاف');
        $this->get(route('companybooks.audit'))->assertOk()->assertDontSee('BAD');
        $this->get(route('companybooks.finding', $id))->assertNotFound();
        $this->artisan('hub:books-audit')->assertSuccessful();
        $this->assertSame(0, DB::table('alert_instances')->where('dedup_key', BooksAudit::key($this->co->id))->where('status', '!=', 'resolved')->count());
    }

    public function test_who_may_not_see_bank_balances_gets_no_cash_finding_and_does_not_decide_over_a_hidden_line(): void
    {
        $this->entry('2026-05-02', [[60, '1500', '0'], [10, '0', '1500']]);
        $this->entry('2026-05-03', [[60, '5', '0'], [10, '0', '4']], ['move_name' => 'TILT']);
        $this->audit();
        $u = $this->reader([$this->co->id], array_diff_key($this->clerkMatrix(), ['banks' => 1]));
        $this->assertFalse(Books::seesCash($u));
        $page = $this->actingAs($u)->get(route('companybooks.audit'))->assertOk()->assertSee('TILT')->assertSee('محجوبٌ عن حسابك مع رصيد البنوك');
        $this->assertMaskedValueAbsent('1,504', $page->getContent());
        $this->get(route('companybooks.finding', $this->one('cash_negative')->id))->assertNotFound();
        $f = $this->one('entries_balance');
        $this->get(route('companybooks.finding', $f->id))->assertOk()->assertSee('في القيد سطرٌ على حساب نقد')->assertSee('والقرارُ لمن يرى الملاحظةَ كاملة');
        $this->assertSame('forbidden', FindingDecision::decide($u, $f->id, ['decision' => 'fine', 'seen' => $f->state])['code']);
        $this->assertSame('saved', FindingDecision::decide($this->clerk, $f->id, ['decision' => 'fine', 'seen' => $f->state])['code']);
    }

    public function test_work_is_one_task_without_amounts_and_comes_back_when_closed_undone(): void
    {
        $this->sale('2026-05-03', '100', '5', ['name' => 'BAD', 'amount_total' => '117', 'amount_residual' => '117']);
        $this->audit();
        $f = $this->one('document_totals');
        $go = fn () => $this->actingAs($this->clerk)->post(route('companybooks.decide', $f->id), ['decision' => 'task', 'seen' => $f->state, 'assignee_id' => $this->clerk->id, 'title' => 'صحّح الفاتورة BAD']);
        $go()->assertSessionHas('ok');
        $go();
        $this->assertSame(1, Task::query()->where('meta->origin->kind', 'books')->count());
        $t = Task::query()->findOrFail($this->one('document_totals')->task_id);
        foreach (['117', '105', 'عميل سين'] as $x) $this->assertStringNotContainsString($x, $t->title . $t->description);
        $this->assertStringContainsString($f->id, json_encode($t->meta));
        $this->assertSame(0, BooksFindings::waiting($this->co->id)->count());
        $this->audit();
        $this->assertSame(0, BooksFindings::waiting($this->co->id)->count(), 'مهمّتُها مفتوحة');
        $t->forceFill(['status' => 'مكتملة'])->save();
        $this->assertTrue(hub_is_closed($t->fresh()->status));
        $this->audit();
        $this->assertSame(1, BooksFindings::waiting($this->co->id)->count(), 'أُغلقت المهمّةُ والشرطُ قائم');
        $this->get(route('companybooks.finding', $f->id))->assertOk()->assertSee('وقد أُغلقت والملاحظةُ قائمة');
        // من لا ينشئ المهامّ يقرّر، ولا يفتح مهمّة
        $u = $this->reader([$this->co->id], array_diff_key($this->clerkMatrix(), ['tasks' => 1]));
        $this->assertSame('task', FindingDecision::decide($u, $f->id, ['decision' => 'task', 'seen' => $f->state])['code']);
        $this->assertSame('saved', FindingDecision::decide($u, $f->id, ['decision' => 'fine', 'seen' => $f->state])['code']);
    }

    public function test_one_alert_for_the_company_reaches_who_can_decide_and_closes_with_the_last_decision(): void
    {
        $reads = $this->reader([$this->co->id], $this->booksMatrix(cash: true));
        $this->sale('2026-05-03', '100', '5', ['name' => 'BAD', 'amount_total' => '110', 'amount_residual' => '110']);
        $this->sale('2026-05-04', '20', '0', ['name' => 'PAID-LEFT', 'payment_state' => 'paid', 'amount_residual' => '4']);
        $this->sale('2026-04-30', '20', '0', ['name' => 'TWO-MONTHS'], '2026-05-01');
        $this->audit();
        $a = DB::table('alert_instances')->where('dedup_key', BooksAudit::key($this->co->id))->first();
        $this->assertStringContainsString('عددُها 4', (string) $a->title, 'الأربعُ المهمّة، وما هو للعلم لا يُعدّ');
        foreach (['110', '105', 'عميل سين', 'BAD'] as $x) $this->assertStringNotContainsString($x, $a->title . $a->body);
        $this->assertSame([1, 0], [HubNotification::where('user_id', $this->clerk->id)->count(), HubNotification::where('user_id', $reads->id)->count()]);
        $this->audit();
        $this->assertSame(1, HubNotification::where('user_id', $this->clerk->id)->count());
        $this->assertSame(1, AlertFindings::visible(DB::table('alert_instances')->where('id', $a->id), $this->clerk)->count());
        $this->assertSame(0, AlertFindings::visible(DB::table('alert_instances')->where('id', $a->id), $this->reader([$this->co->id], ['fin' => ['v' => 1]]))->count());
        foreach (DB::table('books_findings')->get() as $f) FindingDecision::decide($this->clerk, $f->id, ['decision' => 'fine', 'seen' => $f->state]);
        $this->assertSame('resolved', DB::table('alert_instances')->where('id', $a->id)->value('status'), 'قيل في آخرها وبقي التنبيه');
    }

    /** القبول: كلُّ ملاحظةٍ تصل إلى مستندها */
    public function test_every_finding_opens_on_its_document(): void
    {
        $this->sale('2026-05-03', '100', '5', ['name' => 'BAD', 'amount_total' => '110', 'amount_residual' => '110']);
        $this->entry('2026-05-02', [[60, '1500', '0'], [10, '0', '1500']]);
        $this->entry('2026-03-01', [[15, '30', '0'], [12, '0', '30']], ['journal_odoo_id' => 5, 'move_name' => 'MISC/1']);
        $this->entry('2026-03-02', [[60, '30', '0'], [30, '0', '29']], ['journal_odoo_id' => 5, 'move_name' => 'MISC/2']);
        $this->entry('2026-03-03', [[60, '30', '0'], [30, '0', '30']], ['journal_odoo_id' => 5, 'move_name' => 'MISC/5']);
        $this->entry('2026-01-05', [[12, '300', '0', ['due_day' => '2026-02-01', 'partner_odoo_id' => 7]], [40, '0', '300']]);
        [, $l] = $this->entry('2026-05-05', [[10, '20', '0'], [12, '0', '20', ['partner_odoo_id' => 7]]], ['move_name' => 'PAY-MOVE']);
        $this->payment('2026-05-05', '20', ['name' => 'LOOSE', 'move_odoo_id' => DB::table('odoo_ledger_lines')->where('odoo_id', $l)->value('move_odoo_id')]);
        $this->audit();
        $all = DB::table('books_findings')->orderBy('id')->get();
        $this->assertEqualsCanonicalizing(['document', 'entry', 'account', 'company', 'month', 'payment'], $all->pluck('kind')->unique()->all());
        foreach ($all as $f) {
            $page = $this->actingAs($this->clerk)->get(route('companybooks.finding', $f->id))->assertOk()->assertSee($f->reference);
            $one = BooksFindings::one($this->clerk, $f->id);
            $doc = $one['document'];
            $this->assertTrue($doc['name'] !== null || $doc['url'] !== null, "{$f->check_key}: بلا مستند");
            if ($doc['name'] !== null) $this->assertSame($f->reference, $doc['name'], $f->check_key);
            if ($doc['url'] !== null) $this->get($doc['url'])->assertOk();
            if ($doc['entry'] !== []) $page->assertSee($doc['entry'][0]['account']);
        }
    }

    // ── الجوال ──

    private function phone(User $u): array
    {
        $u->forceFill(['password_changed_at' => now()])->save();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        return $this->bearer($this->mobileLogin($u)['access_token']);
    }

    public function test_the_phone_reads_and_decides_with_the_same_rights(): void
    {
        $this->sale('2026-05-03', '100', '5', ['name' => 'BAD', 'amount_total' => '110', 'amount_residual' => '110']);
        $this->entry('2026-05-02', [[60, '1500', '0'], [10, '0', '1500']]);
        $this->audit();
        $f = $this->one('document_totals');
        $h = $this->phone($this->clerk);
        $list = $this->getJson(self::MOBILE, $h)->assertOk()->json('data');
        $this->assertSame([2, 'BAD', '5', 'KWD', 'عميل سين'], [$list['counts']['waiting'], ...array_values(array_intersect_key(collect($list['items'])->firstWhere('id', $f->id), array_flip(['reference', 'amount', 'currency', 'party'])))]);
        $this->assertContains('cash_negative', array_column($list['checks'], 'key'));
        $one = $this->getJson(self::MOBILE . "/{$f->id}", $h)->assertOk()->json('data');
        $this->assertSame(['BAD', true, $f->state, false], [$one['document']['name'], $one['may_decide'], $one['finding']['seen'], $one['document']['withheld']]);
        $post = fn (array $in, array $x = []) => $this->postJson(self::MOBILE . "/{$f->id}/decision", $in, $h + $x);
        $post(['decision' => 'accepted', 'seen' => $f->state])->assertStatus(422);
        $post(['decision' => 'fine', 'seen' => 'قديم'])->assertStatus(409);
        $key = ['Idempotency-Key' => (string) Str::uuid()];
        $post(['decision' => 'accepted', 'reason' => 'متّفقٌ عليه', 'seen' => $f->state], $key)->assertOk()->assertJsonPath('data.finding.state', 'said');
        $post(['decision' => 'accepted', 'reason' => 'متّفقٌ عليه', 'seen' => $f->state], $key)->assertOk()->assertHeader('X-Idempotent-Replay');
        $this->assertSame(1, DB::table('audits')->where('action', FindingDecision::AUDIT_DECIDED)->count());

        // من يقرأ ولا يحرّر، ومن حُجب عنه النقد، ومن ليس من الشركة، ومن أُطفئت عنه
        $reads = $this->phone($this->reader([$this->co->id], array_diff_key($this->booksMatrix(cash: true), ['banks' => 1])));
        $seen = $this->getJson(self::MOBILE, $reads)->assertOk()->json('data');
        $this->assertSame([['نقد دفتريّ سالب'], false], [$seen['hidden'], in_array('cash_negative', array_column($seen['checks'], 'key'), true)]);
        $this->getJson(self::MOBILE . '/' . $this->one('cash_negative')->id, $reads)->assertNotFound();
        $this->postJson(self::MOBILE . "/{$f->id}/decision", ['decision' => 'fine', 'seen' => $f->state], $reads)->assertForbidden();
        $other = $this->company('شركة باء');
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $other->id, true, 'تجربة');
        $s2 = $this->source($other, 'KWD');
        $this->booksOn($other, $s2, '2026-06-15 06:00:00');
        $stranger = $this->phone($this->reader([$other->id], $this->clerkMatrix()));
        $this->getJson(self::MOBILE, $stranger)->assertOk()->assertJsonPath('data.items', []);
        $this->getJson(self::MOBILE . '?company=' . $this->co->id, $stranger)->assertNotFound();
        $this->getJson(self::MOBILE . "/{$f->id}", $stranger)->assertNotFound();
        $this->postJson(self::MOBILE . "/{$f->id}/decision", ['decision' => 'fine', 'seen' => $f->state], $stranger)->assertNotFound();
        $this->getJson(self::MOBILE, $this->phone($this->reader([$this->co->id], ['fin' => ['v' => 1]])))->assertForbidden();
        CompanyFeatures::set($this->owner, BooksAudit::FEATURE, $this->co->id, false, 'إيقاف');
        $this->getJson(self::MOBILE . "/{$f->id}", $this->phone($this->clerk->fresh()))->assertForbidden();
    }
}
