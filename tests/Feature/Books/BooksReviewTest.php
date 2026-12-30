<?php

namespace Tests\Feature\Books;

use App\Models\HubNotification;
use App\Models\Mirror\OdooAccount;
use App\Models\Mirror\OdooJournal;
use App\Models\User;
use App\Support\Ai\Ask\Tools\BooksDebtTool;
use App\Support\Ai\Ask\Tools\BooksProfitTool;
use App\Support\Collaboration\NotificationLink;
use App\Support\Insights\Books\BooksScreen;
use App\Support\Insights\Books\BooksWatch;
use App\Support\Metrics\Books\Aging;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Ops\AlertFindings;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** ما أُصلح بعد المراجعة المستقلة، في الأبواب التي لا تمرّ بها اختباراتُها (`tests/Feature/Review2`) */
class BooksReviewTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private const MAY = ['period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31', 'span' => 'month'];
    private const MOBILE = '/api/mobile/v1/ops/books';

    private function books(?User $u = null): Books
    {
        return Books::for($u ?? $this->owner, $this->co->id);
    }

    private function watch(): array
    {
        CompanyFeatures::set($this->owner, BooksWatch::FEATURE, $this->co->id, true, 'تجربة');

        return BooksWatch::check($this->co->id);
    }

    private function body(string $kind): string
    {
        return (string) DB::table('alert_instances')->where('dedup_key', BooksWatch::key($kind, $this->co->id))->value('body');
    }

    // ── رصيدُ البنوك ──

    /** لا الرصيدُ ولا ما يُجمع فيخرج منه: سائرُ الأرصدة مجموعُها هو بعكس إشارته */
    public function test_who_may_not_see_bank_balances_cannot_read_or_add_them_up_on_any_door(): void
    {
        $this->story();
        $exporter = ['entries' => ['v' => 1, 'export' => 1]];
        $u = $this->reader([$this->co->id], $exporter + $this->booksMatrix());
        $url = fn (string $n, array $x = []) => route("companybooks.{$n}", $x + ['company' => $this->co->id] + self::MAY);
        $closed = [[$url('statement', ['kind' => 'balance'])], [$url('statement', ['kind' => 'trial'])], [$url('statement', ['kind' => 'cashflow'])]];
        foreach (['kind:asset_cash', 'assets', 'equity', 'liabilities', 'unplaced', 'kind:equity'] as $s) $closed[] = [$url('lines', ['section' => $s])];
        foreach (['10', '30', '0'] as $id) $closed[] = [$url('lines', ['account' => $this->src->id . ':' . $id])];
        $closed[] = [$url('lines', ['section' => 'income', 'cash' => '1'])];

        $this->actingAs($u);
        $index = $this->get($url('index'))->assertOk()->assertSee('450.150')->assertSee('700.250')->assertSee('محجوب')->getContent();
        foreach (['1,850.000', '1010 البنك', 'statement/trial', 'statement/balance', 'statement/cashflow'] as $x) $this->assertStringNotContainsString($x, $index);
        foreach ($closed as [$p]) {
            $html = $this->get($p)->assertOk()->assertSee('محجوب')->getContent();
            foreach (['1,850', '1,700.250', '1,000.000', 'MOV9'] as $x) $this->assertStringNotContainsString($x, $html, $p);
        }
        foreach (['balance', 'trial', 'cashflow'] as $k) $this->get($url('export', ['what' => $k]))->assertRedirect()->assertSessionHas('err', Unavailable::text(Unavailable::CASH_HIDDEN));
        $this->get($url('export', ['what' => 'profit']))->assertOk();
        $this->get($url('lines', ['section' => 'income']))->assertOk()->assertSee('1,000.250');
        $this->get($url('lines', ['account' => $this->src->id . ':12']))->assertOk()->assertSee('700.250');

        $said = json_encode([app(BooksProfitTool::class)->run($u, []), app(BooksDebtTool::class)->run($u, [])], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('450.150', $said);
        $this->assertStringNotContainsString('1850.000', $said);

        // ومن له المفتاحُ يفتحها كلَّها
        $this->actingAs($this->reader([$this->co->id], $exporter + $this->booksMatrix(cash: true)));
        $this->get($url('index'))->assertSee('1,850.000');
        foreach ($closed as [$p]) $this->get($p)->assertOk()->assertDontSee('محجوب');
        // ومفتاحُ البنوك مع قاعدةٍ تُخفي رصيدَها حجبٌ
        $this->assertFalse(Books::seesCash($this->reader([$this->co->id], $this->booksMatrix(cash: true), ['field_rules' => ['banks' => ['balance' => 'hide']]])));
    }

    public function test_the_phone_hides_bank_balances_too(): void
    {
        $this->story();
        $h = $this->withHeaders($this->bearer($this->mobileLogin($this->reader([$this->co->id], $this->booksMatrix()))['access_token']));
        $q = fn (array $x = []) => '?' . http_build_query($x + ['company' => $this->co->id] + self::MAY);
        $d = $h->getJson(self::MOBILE . $q())->assertOk()->json('data');
        $this->assertSame([false, 'cash_hidden', null, [], [], ['profit'], '450.150'], [$d['cash_visible'], $d['cash']['state'], $d['cash']['total'], $d['cash']['accounts'], $d['cash']['weeks'], array_column($d['statements'], 'key'), $d['profit']['figures']['net']]);
        foreach (['balance', 'trial', 'cashflow'] as $k) {
            $s = $h->getJson(self::MOBILE . "/statement/{$k}" . $q())->assertOk()->json('data.statement');
            $this->assertSame(['cash_hidden', null, []], [$s['state'], $s['figures'], $s['lines']], $k);
        }
        foreach (['kind:asset_cash', 'equity'] as $s) $h->getJson(self::MOBILE . '/lines' . $q(['section' => $s]))->assertOk()->assertJsonPath('data.state', 'cash_hidden')->assertJsonPath('data.total', null)->assertJsonPath('data.items', []);
    }

    public function test_the_negative_cash_alert_and_its_notification_follow_the_bank_right(): void
    {
        $this->chart();
        $this->entry('2026-05-02', [[60, '100', '0'], [10, '0', '100']]);
        $sees = $this->reader([$this->co->id], $this->booksMatrix(cash: true));
        $blind = $this->reader([$this->co->id], $this->booksMatrix());
        $halfway = $this->reader([$this->co->id], ['banks' => ['v' => 1]] + $this->booksMatrix());   // يرى البنوكَ بلا أرصدتها
        $this->assertSame('raised', $this->watch()['cash_negative']);
        $told = HubNotification::pluck('user_id')->map('strval')->all();
        $this->assertContains((string) $sees->id, $told);
        $open = fn (User $x) => AlertFindings::visible(DB::table('alert_instances')->where('status', '!=', 'resolved'), $x)->get();
        foreach ([$blind, $halfway] as $x) {
            $this->assertNotContains((string) $x->id, $told);
            foreach ($open($x) as $row) {
                $row = AlertFindings::redact($row, $x);
                $this->assertStringNotContainsString('سالب', $row->title . $row->body);
            }
        }
        $this->assertCount(0, $open($blind));
        $this->assertCount(1, $open($sees));

        // نُزع المفتاحُ بعد الإشعار: نصُّه يُحجب، وإشعارُ الذمم يبقى
        $n = HubNotification::where('user_id', $sees->id)->sole();
        $this->assertFalse(NotificationLink::withheld($sees, $n));
        $sees->role->update(['matrix' => $this->booksMatrix()]);
        $sees = User::find($sees->id);
        $this->assertTrue(NotificationLink::withheld($sees, $n));
        $this->assertFalse(NotificationLink::withheld($sees, ['link' => route('companybooks.aging', ['company' => $this->co->id, 'side' => 'receivable'], false)]));
    }

    // ── الأسماء والرواتب ──

    /** المبلغُ يُقرأ كما يُقرأ في قيود Hub (قيدُ الرواتب بمبلغه لكلِّ من يقرأ القيود)، والاسمُ لا */
    public function test_a_salary_line_keeps_its_amount_and_a_receivable_line_keeps_its_party(): void
    {
        $this->story();
        $this->partner(7, 'شركة النور');
        $this->partner(77, 'موظّفٌ بعينه');
        $this->account(61, '6100', 'رواتب', 'expense');
        $this->entry('2026-05-31', [[61, '1234', '0', ['partner_odoo_id' => 77]], [10, '0', '1234', ['partner_odoo_id' => 77]]]);
        $lines = fn (User $u, int $account) => LedgerEvidence::page($this->books($u), ['account' => $this->src->id . ':' . $account, 'to' => '2026-05-31']);
        $u = $this->reader([$this->co->id], $this->booksMatrix(cash: true));
        $p = $lines($u, 61);
        $this->assertSame([['1234.000', null]], array_map(fn ($r) => [$r['debit'], $r['party']], $p['rows']->items()));
        $this->assertStringContainsString('سطور الذمم وحدها', implode(' ', $p['notes']));
        $this->assertSame([null], array_values(array_unique(array_column($lines($u, 10)['rows']->items(), 'party'))), 'والطرفُ الآخر للقيد نفسِه');
        $this->assertSame(['شركة النور'], array_values(array_unique(array_column($lines($u, 12)['rows']->items(), 'party'))));

        $hr = $this->reader([$this->co->id], ['hr' => ['v' => 1, 'fieldsec' => 1]] + $this->booksMatrix());
        $this->assertSame('موظّفٌ بعينه', $lines($hr, 61)['rows']->items()[0]['party']);
        $noNames = $this->reader([$this->co->id], ['hr' => ['v' => 1, 'fieldsec' => 1]] + $this->booksMatrix(false));
        $this->assertNull($lines($noNames, 61)['rows']->items()[0]['party'], 'حقُّ الرواتب لا يفتح الأسماء');
    }

    // ── السطورُ والحداثة ──

    public function test_lines_stop_with_the_same_reason_as_the_statement_on_web_and_phone(): void
    {
        $this->story();
        $open = ['section' => 'income', 'from' => '2026-05-01', 'to' => '2026-05-31'];
        $this->assertSame(['ok', '-1000.250'], [($p = LedgerEvidence::page($this->books(), $open))['state'], $p['total']]);
        $cursor = DB::table('odoo_sync_cursors')->where('entity', 'ledger@' . $this->src->odoo_id);
        $cursor->update(['complete_through_utc' => '2026-05-10 09:00:00']);
        $this->entry('2026-05-10', [[10, '7', '0'], [40, '0', '7']]);   // يومٌ وصل بعضُه
        $p = LedgerEvidence::page($this->books(), $open);
        $this->assertSame(['ok', '-1000.250', Statements::profit($this->books(), DateRange::of('2026-05-01', '2026-05-31', 'month'))['figures']['income']], [$p['state'], $p['total'], '1000.250']);
        $this->assertStringContainsString('2026-05-09', implode(' ', $p['notes']));

        $cursor->update(['first_completed_at' => null, 'complete_through_utc' => null]);
        $p = LedgerEvidence::page($this->books(), $open);
        $this->assertSame([Unavailable::NEVER_SYNCED, null, 0], [$p['state'], $p['total'], $p['rows']->total()]);
        $h = $this->withHeaders($this->bearer($this->mobileLogin($this->owner)['access_token']));
        $d = $h->getJson(self::MOBILE . '/lines?' . http_build_query(['company' => $this->co->id] + $open))->assertOk()->json('data');
        $this->assertSame([Unavailable::NEVER_SYNCED, null, null, null, [], 0], [$d['state'], $d['debit'], $d['credit'], $d['total'], $d['items'], $d['count']]);
        $this->assertStringContainsString('استيراد', $d['reason']);
        $h->getJson(self::MOBILE . '/lines?' . http_build_query(['company' => $this->co->id, 'section' => 'income', 'from' => '2026-06-01', 'to' => '2026-05-01']))->assertNotFound();
    }

    // ── قائمةُ الدخل ──

    public function test_each_period_has_the_gross_of_its_own_cost(): void
    {
        $this->story();
        $f = fn (string $a, string $z) => Statements::profit($this->books(), DateRange::of($a, $z, 'month'))['figures'];
        $may = $f('2026-05-01', '2026-05-31');
        $this->assertSame(['600.150', '400.100', null, null], [$may['gross'], $may['cost_of_sales'], $may['previous']['gross'], $may['previous']['cost_of_sales']]);
        $june = $f('2026-06-01', '2026-06-14');
        $this->assertSame([null, null, '600.150'], [$june['gross'], $june['cost_of_sales'], $june['previous']['gross']], 'ومقابلُه 1–14 مايو وفيه تكلفة');
    }

    public function test_a_closing_entry_is_said_in_either_period_and_an_owners_expense_is_not_one(): void
    {
        $this->chart();
        $this->entry('2025-07-01', [[10, '800', '0'], [40, '0', '800']]);
        $this->entry('2025-08-01', [[60, '300', '0'], [30, '0', '300']], ['move_name' => 'OWNER-PAID']);
        $year = fn (string $y) => Statements::profit($this->books(), DateRange::of("{$y}-01-01", "{$y}-12-31", 'year'));
        $this->assertSame(['500.000', []], [$year('2025')['figures']['net'], $year('2025')['gaps']]);
        $this->entry('2025-12-31', [[40, '800', '0'], [60, '0', '300'], [30, '0', '500']], ['move_name' => 'CLOSE/2025']);
        $s = $year('2025');
        $this->assertSame([['closing_entry', '500.000']], array_map(fn ($g) => [$g['code'], $g['amount']], $s['gaps']));
        $this->assertStringContainsString('CLOSE/2025', $s['gaps'][0]['text']);
        $this->assertStringContainsString('500.000', $s['gaps'][0]['text']);
        // يناير يُقابَل بديسمبر الذي أُقفلت فيه السنة: خسارتُه ٥٠٠ من القيد وحدَه
        $s = Statements::profit($this->books(), DateRange::of('2026-01-01', '2026-01-31', 'month'));
        $this->assertSame(['0.000', '-500.000', 'closing_entry'], [$s['figures']['net'], $s['figures']['previous']['net'], $s['gaps'][0]['code']]);
        $this->assertStringContainsString('في فترة المقارنة', $s['gaps'][0]['text']);
    }

    // ── الذمم ──

    /** دفعةُ العميل تُخصم من دَينه هو ومن أقدمه */
    public function test_netting_stays_inside_each_party(): void
    {
        $this->chart();
        $inv = fn (int $who, string $amount, string $due) => $this->entry('2026-02-01', [[12, $amount, '0', ['due_day' => $due, 'partner_odoo_id' => $who]], [40, '0', $amount]]);
        $pay = fn (int $who, string $amount) => $this->entry('2026-06-10', [[10, $amount, '0'], [12, '0', $amount, ['partner_odoo_id' => $who]]]);
        $inv(7, '1000', '2026-03-01');
        $inv(7, '500', '2026-08-01');
        $pay(7, '400');
        $inv(8, '200', '2026-03-01');
        $pay(8, '900');
        $o = Aging::owed($this->books(), 'receivable', '2026-06-14');
        $this->assertSame(['1100.000', '600.000'], [$this->books()->text($o['owed']), $this->books()->text($o['late60'])]);
        $s = Aging::summary($this->books(), 'receivable', '2026-06-14');
        $this->assertSame(['400.000', '1200.000', '-1300.000'], [$s['total'], $s['overdue'], $s['unapplied']]);
        $this->watch();
        $this->assertStringContainsString('54.5%', $this->body('overdue'));
        $this->partner(7, 'أ');
        $this->assertSame(['متأخّرٌ منذ 105 أيام', 'له رصيدٌ لم يُطابَق'], array_column(Aging::parties($this->books(), 'receivable', '2026-06-14')->items(), 'standing'));
        $this->entry('2026-06-01', [[21, '50', '0', ['partner_odoo_id' => 9]], [10, '0', '50']]);
        $this->assertSame(['لنا عنده رصيدٌ لم يُطابَق'], array_column(Aging::parties($this->books(), 'payable', '2026-06-14')->items(), 'standing'));
    }

    // ── حسابُ التعليق ──

    private function journal(?int $suspense): void
    {
        OdooJournal::query()->delete();
        DB::table('odoo_journals')->insert(['id' => (string) \Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'odoo_id' => 5, 'name' => 'البنك', 'type' => 'bank', 'suspense_account_odoo_id' => $suspense]);
    }

    public function test_the_suspense_account_is_the_one_odoo_names_and_a_reversed_one_is_not_open(): void
    {
        $this->chart();
        $this->account(17, '1017', 'حساب التعليق', 'asset_current');
        $this->account(18, '1018', 'مقبوضات معلّقة', 'asset_current');
        $this->account(16, '1600', 'تأمينات', 'asset_current');
        $bank = ['journal_odoo_id' => 5];
        $this->entry('2026-03-01', [[10, '750', '0'], [17, '0', '750']], $bank);
        $this->entry('2026-03-01', [[16, '90', '0'], [10, '0', '90']], $bank);

        // لم تُقرأ العلامتان بعد: لا دليلَ على أنه وسيط ولا على أنه ليس وسيطاً
        $this->journal(null);
        $this->assertSame('unknown', $this->watch()['suspense']);
        // قُرئتا: التأميناتُ لا تقبل المطابقة، والتعليقُ سمّاه دفترُ البنك
        OdooAccount::query()->update(['reconcile' => false]);
        $this->assertSame('fine', $this->watch()['suspense']);
        $this->journal(17);
        $this->assertSame('raised', $this->watch()['suspense']);
        $this->assertStringContainsString('حساب التعليق', $this->body('suspense'));
        $this->assertStringNotContainsString('تأمينات', $this->body('suspense'));
        $this->assertStringNotContainsString('استدلال', $this->body('suspense'));
        // عُكس بقيدٍ يدويّ: سطراه لا يُطابَقان أبداً، ولا معلَّقَ فيه
        $this->entry('2026-06-01', [[17, '750', '0'], [40, '0', '750']]);
        $this->assertSame('fine', $this->watch()['suspense']);

        // وحسابٌ يقبل المطابقة وسيطٌ ولو لم يُطابَق فيه شيءٌ قطّ
        OdooAccount::where('odoo_id', 18)->update(['reconcile' => true]);
        $this->entry('2026-04-01', [[18, '30', '0'], [12, '0', '30']], $bank);
        $this->assertContains($this->watch()['suspense'], ['raised', 'reopened']);
        $this->assertStringContainsString('مقبوضات معلّقة', $this->body('suspense'));
    }

    public function test_an_inferred_clearing_account_is_called_an_inference(): void
    {
        $this->chart();
        $this->journal(null);
        $this->account(15, '1500', 'وسيط', 'asset_current');
        [, $a] = $this->entry('2026-03-01', [[12, '0', '10'], [15, '10', '0']], ['journal_odoo_id' => 5]);
        [$z] = $this->entry('2026-03-03', [[15, '0', '10'], [10, '10', '0']], ['journal_odoo_id' => 5]);
        $this->reconcile($a, $z, '10', '2026-03-03');
        $this->entry('2026-04-01', [[15, '30', '0'], [12, '0', '30']], ['journal_odoo_id' => 5]);
        $this->assertSame('raised', $this->watch()['suspense']);
        $this->assertStringContainsString('استدلالاً', $this->body('suspense'));
    }

    public function test_held_rows_leave_every_rule_unknown(): void
    {
        $this->chart();
        $this->entry('2026-02-01', [[12, '300', '0', ['due_day' => '2026-03-01']], [40, '0', '300']]);
        $this->entry('2026-05-02', [[60, '100', '0'], [10, '0', '99']]);
        DB::table('odoo_sync_rejects')->insert(['id' => (string) \Str::uuid(), 'connection_id' => $this->src->connection_id, 'entity' => 'ledger', 'odoo_id' => 1, 'odoo_company_id' => $this->src->id, 'code' => 'write', 'last_tried_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(array_fill_keys(BooksWatch::KINDS, 'unknown'), $this->watch());
        DB::table('odoo_sync_rejects')->delete();
        $r = $this->watch();
        $this->assertSame(['raised', 'raised', 'raised'], [$r['overdue'], $r['unbalanced'], $r['cash_negative']]);
    }

    // ── الأداة ──

    public function test_the_tool_link_opens_the_days_that_were_read_and_every_preset_agrees_with_the_screen(): void
    {
        $this->story();
        foreach (['month', 'last_month', 'days30', 'quarter', 'year'] as $p) {
            $m = app(BooksProfitTool::class)->run($this->owner, ['period' => $p])->measured;
            parse_str((string) parse_url($m[0]->source, PHP_URL_QUERY), $q);
            $pick = BooksScreen::filters($q, [$this->co->id => 'x']);
            $s = Statements::profit($this->books(), $pick['range'], $pick['f']['compare']);
            $this->assertSame([null, $m[0]->value, $m[0]->period], [$pick['bad'], $s['figures']['net'], ['from' => $s['period']['from'], 'to' => $s['period']['to']]], $p);
            $was = array_column($m, 'value', 'label')['الربح في الدفاتر — الفترةُ المقابلة'] ?? null;
            $this->assertSame($was, $s['figures']['previous']['net'] ?? null, $p);
        }
        $r = app(BooksProfitTool::class)->run($this->owner, ['from' => '2020-01-01', 'to' => '2026-05-31', 'company' => $this->co->name_ar]);
        $this->assertSame([], $r->measured, 'وإن نُودي بلا فحص');
    }
}
