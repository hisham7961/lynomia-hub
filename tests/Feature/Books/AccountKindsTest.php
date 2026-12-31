<?php

namespace Tests\Feature\Books;

use App\Models\User;
use App\Support\Ai\Ask\AskTools;
use App\Support\Insights\Books\Kinds\AccountSorting;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Kinds\GivenKinds;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Platform\CompanyFeatures;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** E-056: النوعُ يقوله إنسان، والمجموعُ مجموعُ قائمة الدخل، وما لم يُقل فيه شيءٌ غيرُ مصنَّفٍ لا متفرّقات */
class AccountKindsTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->story();
        $this->account(61, '6100', 'حملات إعلان', 'expense');
        $this->account(62, '6200', 'مصروف متنوّع', 'expense_other');
        $this->account(63, '6300', 'إهلاك السيارات', 'expense_depreciation');
        $this->entry('2026-05-21', [[61, '70.500', '0'], [62, '12.250', '0'], [63, '30', '0'], [10, '0', '112.750']]);
        $this->on($this->co->id);
        $this->clerk = $this->reader([$this->co->id], $this->matrix());
    }

    private function on(string $id, bool $on = true): void
    {
        CompanyFeatures::set($this->owner, GivenKinds::FEATURE, $id, $on, 'تجربة');
    }

    private function matrix(array $entries = ['v' => 1, 'e' => 1]): array
    {
        return array_replace($this->booksMatrix(cash: true), ['entries' => $entries]);
    }

    private function sheet(string $kind = 'expense_kinds'): array
    {
        return Statements::of(Books::for($this->clerk, $this->co->id), $kind, DateRange::of('2026-05-01', '2026-05-31'));
    }

    /** @return array<string, string> سطورُ المجاميع: المفتاحُ ⇒ مبلغُه */
    private function totals(string $kind = 'expense_kinds'): array
    {
        return collect($this->sheet($kind)['lines'])->where('level', 'total')->mapWithKeys(fn ($l) => [$l['key'] => $l['amounts']['amount']])->all();
    }

    /** @return array<string, string> */
    private function phone(User $u): array
    {
        return $this->bearer($this->mobileLogin($u)['access_token']);
    }

    private function key(int $account): string
    {
        return $this->src->id . ':' . $account;
    }

    private function give(int $account, ?string $kind, string $seen = '', ?User $u = null)
    {
        return $this->actingAs($u ?? $this->clerk)->post('/company-books/kinds', ['company' => $this->co->id, 'account' => $this->key($account), 'kind' => $kind, 'seen' => $seen]);
    }

    public function test_the_kinds_add_up_to_the_income_statement_and_the_unsorted_stands_alone(): void
    {
        $this->assertSame(['kind:depreciation' => '30.000', 'kind:unclassified' => '232.750', 'total:operating_expenses' => '262.750'], $this->totals(), 'ما يقوله نوعُ الحساب في أودو وحدَه مصنَّف');
        $this->give(60, 'rent')->assertRedirect()->assertSessionHas('ok');
        $this->give(61, 'marketing')->assertSessionHas('ok');
        $t = $this->totals();
        $this->assertSame(['kind:rent' => '150.000', 'kind:marketing' => '70.500', 'kind:depreciation' => '30.000', 'kind:unclassified' => '12.250', 'total:operating_expenses' => '262.750'], $t);
        $p = Statements::of(Books::for($this->clerk, $this->co->id), 'profit', DateRange::of('2026-05-01', '2026-05-31'));
        $this->assertSame($p['figures']['expenses'], $t['total:operating_expenses']);
        $this->assertSame($p['figures']['income'], $this->totals('income_kinds')['total:income']);
        $s = $this->sheet();
        $this->assertSame(['262.750', '12.250', 1], [$s['figures']['total'], $s['figures']['unclassified'], $s['figures']['accounts']]);
        $this->assertStringContainsString('حسابٌ واحدٌ لم يُصنَّف', collect($s['gaps'])->firstWhere('code', 'unclassified')['text']);
        $this->assertStringNotContainsString('تكلفة البضاعة', json_encode($s['lines'], JSON_UNESCAPED_UNICODE), 'تكلفةُ المبيعات قسمٌ آخر');
    }

    public function test_a_suggestion_shows_its_evidence_and_writes_nothing(): void
    {
        $rows = array_column(AccountSorting::accounts($this->clerk, Books::for($this->clerk, $this->co->id), 'expense')['rows'], null, 'code');
        $this->assertSame(['rent', 'الإيجارات'], [$rows['6000']['suggestion']['kind'], $rows['6000']['suggestion']['label']]);
        $this->assertStringContainsString('ايجار', $rows['6000']['suggestion']['why']);
        $this->assertNull($rows['6200']['suggestion'], 'لا دليلَ فلا اقتراح');
        $this->assertSame(['depreciation', 'stated', null], [$rows['6300']['kind'], $rows['6300']['by'], $rows['6300']['suggestion']]);
        $this->assertNull($rows['6000']['kind']);
        $this->assertSame(0, DB::table(GivenKinds::TABLE)->count());
        $this->actingAs($this->clerk)->get("/company-books/kinds?company={$this->co->id}")->assertOk()->assertSee('غير مصنَّف')->assertSee('اقبل «الإيجارات»', false)->assertSee('من نوع الحساب في أودو');
        // اسمٌ يشير إلى نوعين لا يُقترح له
        $this->account(64, '6400', 'إيجار سيارات التوصيل', 'expense');
        $this->entry('2026-05-22', [[64, '5', '0'], [10, '0', '5']]);
        $rows = array_column(AccountSorting::accounts($this->clerk, Books::for($this->clerk, $this->co->id), 'expense')['rows'], null, 'code');
        $this->assertNull($rows['6400']['suggestion']);
    }

    public function test_what_another_company_said_is_evidence_only_for_who_reads_it(): void
    {
        $other = $this->company('شركة باء');
        $this->booksOn($other, $two = $this->source($other, 'KWD', 2, $this->src->connection_id));
        $this->account(62, '6200', 'مصروف متنوّع', 'expense_other', $two);
        $this->on($other->id);
        $boss = $this->reader([$other->id, $this->co->id], $this->matrix());
        $this->assertTrue(AccountSorting::give($boss, $other->id, $two->id . ':62', 'administrative', null, '')['ok']);
        $why = fn (User $u) => array_column(AccountSorting::accounts($u, Books::for($u, $this->co->id), 'expense')['rows'], null, 'code')['6200']['suggestion'];
        $this->assertStringContainsString('شركة باء', $why($boss)['why']);
        $this->assertSame('administrative', $why($boss)['kind']);
        $this->assertNull($why($this->clerk));
        $this->assertArrayNotHasKey('kind:administrative', $this->totals(), 'قولُ شركةٍ لا يصنّف غيرَها');
    }

    public function test_only_who_edits_entries_says_it_and_only_for_their_company_accounts(): void
    {
        $look = function (User $u): void {
            $this->give(60, 'rent', '', $u)->assertForbidden();
            $this->actingAs($u)->get("/company-books/kinds?company={$this->co->id}")->assertOk()->assertDontSee('اقبل «');
        };
        $look($this->reader([$this->co->id], $this->matrix(['v' => 1])));
        \App\Models\Setting::updateOrCreate(['key' => 'approval.rules'], ['value' => 'entries:e']);
        \Illuminate\Support\Facades\Cache::flush();
        $look($this->clerk);
        \App\Models\Setting::where('key', 'approval.rules')->delete();
        \Illuminate\Support\Facades\Cache::flush();
        $this->give(60, 'rent', '', $this->reader([$this->co->id], ['fin' => ['v' => 1], 'entries' => ['v' => 0]]))->assertForbidden();
        $other = $this->company('شركة باء');
        $this->booksOn($other, $two = $this->source($other, 'KWD', 2));
        $this->account(90, '9000', 'إيجار باء', 'expense', $two);
        $this->on($other->id);
        $this->actingAs($this->clerk)->post('/company-books/kinds', ['company' => $other->id, 'account' => $two->id . ':90', 'kind' => 'rent', 'seen' => ''])->assertNotFound();
        $this->actingAs($this->clerk)->post('/company-books/kinds', ['company' => $this->co->id, 'account' => $two->id . ':90', 'kind' => 'rent', 'seen' => ''])->assertNotFound();
        foreach ([10, 50, 999] as $id) $this->give($id, 'rent')->assertNotFound();   // نقدٌ، وتكلفةُ مبيعات، ومجهول
        $this->give(60, 'products')->assertSessionHas('err');   // نوعُ إيرادٍ لمصروف
        $this->assertSame(0, DB::table(GivenKinds::TABLE)->count());
        $this->actingAs($this->clerk)->get("/company-books/kinds?company={$other->id}")->assertNotFound();
    }

    public function test_a_colleague_is_not_overwritten_unseen_and_every_word_is_audited(): void
    {
        $this->give(60, 'rent')->assertSessionHas('ok');
        $this->give(60, 'utilities')->assertSessionHas('err');
        $this->assertSame('rent', DB::table(GivenKinds::TABLE)->value('kind'));
        $this->give(60, 'utilities', 'rent')->assertSessionHas('ok');
        $this->give(60, null, 'utilities')->assertSessionHas('ok');
        $this->assertSame(0, DB::table(GivenKinds::TABLE)->count());
        $a = DB::table('audits')->where('action', AccountSorting::AUDIT_GIVEN)->orderBy('id')->get();
        $this->assertCount(3, $a);
$this->assertSame(['غير مصنَّف', 'الإيجارات'], [json_decode((string) $a[0]->before, true)['النوع'], json_decode((string) $a[0]->after, true)['النوع']]);
    }

    public function test_an_account_moved_to_the_other_side_in_odoo_is_unsorted_again_and_a_fresh_import_keeps_what_was_said(): void
    {
        $this->give(60, 'rent')->assertSessionHas('ok');
        DB::table('odoo_accounts')->where('odoo_id', 60)->update(['id' => (string) \Illuminate\Support\Str::uuid(), 'name' => 'إيجار المحل']);   // أُعيد استيرادُه
        $this->assertSame('150.000', $this->totals()['kind:rent']);
        DB::table('odoo_accounts')->where('odoo_id', 60)->update(['kind' => 'income']);
        $this->assertArrayNotHasKey('kind:rent', $this->totals());
        $this->assertSame('850.250', $this->totals('income_kinds')['kind:unclassified']);
    }

    public function test_off_means_no_door_at_all(): void
    {
        $this->give(60, 'rent')->assertSessionHas('ok');
        $this->on($this->co->id, false);
        $this->actingAs($this->clerk)->get("/company-books/statement/expense_kinds?company={$this->co->id}")->assertNotFound();
        $this->actingAs($this->clerk)->get("/company-books?company={$this->co->id}")->assertOk()->assertDontSee('المصروفات بأنواعها')->assertDontSee('تصنيف الحسابات');
        $this->give(61, 'marketing')->assertNotFound();
        $this->assertNull(ReportCatalogue::find($this->clerk, 'expense_kinds'));
        $this->assertArrayNotHasKey('expense_kinds', ReportCatalogue::readable($this->clerk));
        $this->assertNotNull(ReportCatalogue::find($this->clerk, 'profit'));
        $h = $this->phone($this->clerk);
        $this->getJson('/api/mobile/v1/ops/books/kinds', $h)->assertForbidden();
        $this->getJson("/api/mobile/v1/ops/books/statement/expense_kinds?company={$this->co->id}", $h)->assertNotFound();
        // وقبل أن تُشغَّل الهجرة
        $this->on($this->co->id);
        Schema::drop(GivenKinds::TABLE);
        \App\Support\Platform\SchemaCache::flush();
        $this->actingAs($this->clerk)->get('/company-books/kinds')->assertOk()->assertSee('لم يُفعَّل');
        $this->actingAs($this->clerk)->get("/company-books?company={$this->co->id}")->assertOk();
    }

    public function test_the_same_answer_on_the_screen_the_report_the_phone_and_ask(): void
    {
        $this->give(60, 'rent')->assertSessionHas('ok');
        $q = ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31'];
        $this->actingAs($this->clerk)->get('/company-books/statement/expense_kinds?' . http_build_query($q))->assertOk()->assertSee('مجموع الإيجارات')->assertSee('262.750')->assertSee('مصروفاتٌ غيرُ مصنَّفة');
        $r = ReportRun::open($this->clerk, 'expense_kinds', $q);
        $this->assertSame('262.750', $r?->answer()['headline']['value']);
        $this->assertSame($this->totals()['kind:unclassified'], $r->answer()['measures'][0]['value']);
        $h = $this->phone($this->clerk);
        $this->assertSame($this->sheet()['figures'], $this->getJson('/api/mobile/v1/ops/books/statement/expense_kinds?' . http_build_query($q), $h)->assertOk()->json('data.statement.figures'));
        $k = $this->getJson("/api/mobile/v1/ops/books/kinds?company={$this->co->id}", $h)->assertOk()->json('data');
        $this->assertSame([2, true], [$k['waiting'], $k['may']]);
        $this->assertSame('rent', collect($k['items'])->firstWhere('code', '6000')['seen']);
        $body = ['company' => $this->co->id, 'account' => $this->key(61), 'kind' => 'marketing', 'seen' => ''];
        $this->postJson('/api/mobile/v1/ops/books/kinds', $body, $h + ['Idempotency-Key' => 'kinds-0001'])->assertOk()->assertJsonPath('data.kind', 'marketing');
        $this->postJson('/api/mobile/v1/ops/books/kinds', ['kind' => 'rent'] + $body, $h + ['Idempotency-Key' => 'kinds-0002'])->assertStatus(409);
        $this->clerk->role->forceFill(['flags' => [\App\Support\Ai\Ask\AskPolicy::FLAG => 1]])->save();
        $a = AskTools::run('hub_run_report', ['report' => 'expense_kinds', 'company' => (string) $this->co->id, 'period' => 'last_month'], $this->clerk->fresh());
        $this->assertStringContainsString('262.75', (string) json_encode($a, JSON_UNESCAPED_UNICODE));
    }
}
