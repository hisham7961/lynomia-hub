<?php

namespace Tests\Feature\Books;

use App\Models\Mirror\OdooCheck;
use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Ai\Ask\AskTools;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Ledger;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\Books\Tax\RecordedTax;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\Unavailable;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportRun;
use App\Support\Sources\SourceMonths;
use App\Support\Sources\SourceQuality;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** B-020: الضريبةُ كما سُجّلت، بمجموعاتها، والفرقُ يُسمّى ولا يُصحَّح */
class RecordedTaxTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private const BASIC = ['tax_odoo_id' => 1, 'tax_name' => 'ضريبة 5٪', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أساسية'];
    private const LOCAL = ['tax_odoo_id' => 2, 'tax_name' => 'رسم', 'tax_group_odoo_id' => 8, 'tax_group_name' => 'رسوم'];

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->chart();
        $this->account(70, '2300', 'ضريبة', 'liability_current');
        // مايو: فاتورتان ومرتجعٌ وفاتورةُ مورّدٍ وقيدٌ يدويّ. وفاتورةٌ في أبريل ومسودةٌ لا تُحسبان
        $this->doc(100, 'out_invoice', '2026-05-02', '100', '5', [[self::BASIC, '0', '5']]);
        $this->doc(101, 'out_invoice', '2026-05-10', '200', '13', [[self::BASIC, '0', '10'], [self::LOCAL, '0', '3']]);
        $this->doc(102, 'out_refund', '2026-05-31', '20', '1', [[self::BASIC, '1', '0']]);
        $this->entry('2026-05-12', [[50, '40', '0'], [70, '2', '0', self::BASIC], [21, '0', '42']], ['move_type' => 'in_invoice']);
        $this->entry('2026-05-13', [[70, '0', '0.250', ['tax_odoo_id' => 3, 'tax_name' => 'قديمة']], [60, '0.250', '0']]);
        $this->doc(103, 'out_invoice', '2026-04-30', '100', '5', [[self::BASIC, '0', '5']]);
        $this->entry('2026-05-14', [[70, '0', '900', self::BASIC], [12, '900', '0']], ['state' => 'draft', 'move_type' => 'out_invoice']);
        $this->on($this->co->id);
        $this->clerk = $this->reader([$this->co->id], $this->booksMatrix(cash: true));
    }

    private function on(string $id, bool $on = true): void
    {
        CompanyFeatures::set($this->owner, RecordedTax::FEATURE, $id, $on, 'تجربة');
    }

    /** @param list<array{0: array<string, mixed>, 1: string, 2: string, 3?: array<string, mixed>}> $taxes */
    private function doc(int $move, string $type, string $day, string $net, string $tax, array $taxes, array $x = [], ?OdooCompany $s = null): void
    {
        $this->invoice($day, $net, [], $x + ['odoo_id' => $move, 'name' => "INV/{$move}", 'move_type' => $type, 'amount_tax' => $tax, 'amount_total' => (string) \Brick\Math\BigDecimal::of($net)->plus($tax)], $s);
        $this->entry($day, array_map(fn ($t) => [70, $t[1], $t[2], $t[0] + ($t[3] ?? [])], $taxes), ['move_odoo_id' => $move, 'move_type' => $type, 'move_name' => "INV/{$move}"], $s);
    }

    private function sheet(?User $u = null, string $from = '2026-05-01', string $to = '2026-05-31', ?string $co = null): array
    {
        return Statements::of(Books::for($u ?? $this->clerk, $co ?? $this->co->id), RecordedTax::SHEET, DateRange::of($from, $to));
    }

    private function hide(string $field): User
    {
        $this->clerk->role->forceFill(['field_rules' => ['fin' => [$field => 'hide']]])->save();

        return $this->clerk->fresh();
    }

    private function phone(User $u): array
    {
        return $this->bearer($this->mobileLogin($u)['access_token']);
    }

    public function test_المجموعُ_بمجموعاته_كما_كُتب_والمرتجعُ_مطروح(): void
    {
        $s = $this->sheet();
        $this->assertSame(['17.000', '2.000', '0.250', 3, 0], [$s['figures']['sale'], $s['figures']['purchase'], $s['figures']['other'], $s['figures']['documents'], $s['figures']['differ']]);
        $groups = collect($s['lines'])->filter(fn ($l) => str_starts_with($l['key'], 'group:'))->map(fn ($l) => [explode(':', $l['key'])[1], $l['label'], $l['amounts']['amount']])->values()->all();
        $this->assertSame([['sale', 'أساسية', '14.000'], ['sale', 'رسوم', '3.000'], ['purchase', 'أساسية', '2.000'], ['other', 'بلا مجموعةٍ في أودو', '0.250']], $groups);
        $this->assertSame([], $s['gaps']);
        $this->assertStringNotContainsString('واجبة السداد', (string) json_encode($s, JSON_UNESCAPED_UNICODE));
    }

    /** لا رقمَ ثانياً: مجموعُها حركةُ حساب الضريبة، وضريبةُ المبيعات ما تقوله مقابلةُ أودو عن الفواتير نفسِها */
    public function test_ويساوي_حركةَ_حساب_الضريبة_وضريبةَ_فواتير_البيع(): void
    {
        $f = $this->sheet()['figures'];
        $moved = DB::table('odoo_ledger_lines')->where('account_odoo_id', 70)->where('state', 'posted')->whereBetween('entry_day', ['2026-05-01', '2026-05-31'])->sum(DB::raw('credit - debit'));
        $this->assertTrue(Ledger::decimal($f['sale'])->minus($f['purchase'])->plus($f['other'])->isEqualTo(Ledger::decimal($moved)));

        $t = fn (string $type, string $v) => ['key' => "KWD|{$type}|amount_tax", 'source' => $v, 'mirror' => (string) DB::table('odoo_invoices')->where('move_type', $type)->whereBetween('invoice_day', ['2026-05-01', '2026-05-31'])->sum('amount_tax')];
        $this->check([$t('out_invoice', '18'), $t('out_refund', '1')]);
        $this->assertSame($f['sale'], SourceMonths::of($this->clerk, $this->co->id, 'sales_tax')['rows'][0]['mirror']);
    }

    private function check(array $totals, string $status = 'agrees'): void
    {
        OdooCheck::query()->forceCreate(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'measure' => 'invoices', 'from_day' => '2026-05-01', 'to_day' => '2026-05-31',
            'status' => $status, 'source_count' => 3, 'mirror_count' => 3, 'missing' => 0, 'extra' => 0, 'changed' => 0, 'totals' => $totals, 'checked_at' => now()]);
    }

    public function test_والمستندُ_الذي_لا_يوافق_سطورَه_يُسمّى_ولا_يُصحَّح(): void
    {
        $this->doc(110, 'out_invoice', '2026-05-20', '100', '5', [[self::BASIC, '0', '4']]);
        $this->doc(111, 'out_invoice', '2026-05-21', '100', '7', []);
        // تقريبُ سطرَين: فلسان لا يُعدّان فرقاً، وثلاثةٌ تُعدّ
        $this->doc(112, 'out_invoice', '2026-05-22', '100', '5.002', [[self::BASIC, '0', '2.5'], [self::LOCAL, '0', '2.5']]);
        $this->doc(113, 'out_invoice', '2026-05-23', '100', '5.003', [[self::BASIC, '0', '2.5'], [self::LOCAL, '0', '2.5']]);
        // بالدولار: يُقارن بعملة المستند لا بعملة الدفتر
        $this->doc(114, 'out_invoice', '2026-05-24', '100', '5', [[self::BASIC, '0', '1.535', ['document_amount' => '-5']]], ['currency_code' => 'USD']);
        $before = [DB::table('odoo_invoices')->orderBy('id')->get()->toJson(), DB::table('odoo_ledger_lines')->orderBy('id')->get()->toJson()];

        $s = $this->sheet();
        $this->assertSame([8, 3], [$s['figures']['documents'], $s['figures']['differ']]);
        $named = collect($s['lines'])->filter(fn ($l) => str_starts_with($l['key'], 'doc:'))->pluck('note', 'label')->all();
        $this->assertSame(['INV/113', 'INV/111', 'INV/110'], array_keys($named));
        $this->assertStringContainsString('والفرقُ 1.000', $named['INV/110']);
        $this->assertStringContainsString('لا سطرَ ضريبة', $named['INV/111']);
        $this->assertSame('tax_differs', $s['gaps'][0]['code']);
        $this->assertSame($before, [DB::table('odoo_invoices')->orderBy('id')->get()->toJson(), DB::table('odoo_ledger_lines')->orderBy('id')->get()->toJson()]);
    }

    public function test_وما_لم_يُعَد_استيرادُه_مجهولٌ_لا_صفر(): void
    {
        $cursor = fn (array $x) => DB::table('odoo_sync_cursors')->where('entity', 'ledger@' . $this->src->odoo_id)->update($x);
        $cursor(['transform_version' => 1]);
        $s = $this->sheet();
        $this->assertSame([Unavailable::NEVER_SYNCED, null, []], [$s['state'], $s['figures'], $s['lines']]);
        $this->assertStringContainsString('لا صفر', $s['reason']);

        // قُرئ الدفترُ ولا سطرَ فيه باسم ضريبة، وعلى فواتيره ضريبة: لم تصل، لا صفر
        $cursor(['transform_version' => 2]);
        $was = DB::table('odoo_ledger_lines')->whereNotNull('tax_odoo_id')->pluck('id')->all();
        DB::table('odoo_ledger_lines')->update(['tax_odoo_id' => null]);
        $this->assertNull($this->sheet()['figures']);
        DB::table('odoo_ledger_lines')->whereIn('id', $was)->update(['tax_odoo_id' => 1]);
        $this->assertSame('17.000', $this->sheet()['figures']['sale'] ?? null);

        $cursor(['transform_version' => 2, 'cursor_write_utc' => '2026-01-01 00:00:00', 'window_from_utc' => null]);
        $this->assertNull($this->sheet()['figures'], 'إعادةُ قراءةٍ لم تكتمل');

        (require database_path('migrations/2027_01_09_000106_add_recorded_tax_to_odoo_ledger_lines.php'))->down();
        SchemaCache::flush();
        try {
            $this->assertNull($this->sheet()['figures'], 'قبل الهجرة');
            $this->assertSame(1, \App\Support\Sources\Odoo\ReadModels::version('ledger'));
        } finally {
            (require database_path('migrations/2027_01_09_000106_add_recorded_tax_to_odoo_ledger_lines.php'))->up();
            SchemaCache::flush();
        }
    }

    public function test_ولا_تختلط_شركتان(): void
    {
        $other = $this->company('شركة باء');
        $s = $this->source($other, 'KWD');
        $this->booksOn($other, $s, '2026-06-15 06:00:00');
        $this->doc(100, 'out_invoice', '2026-05-02', '100', '77', [[self::BASIC, '0', '77']], [], $s);
        $this->on($other->id);
        $both = $this->reader([$this->co->id, $other->id], $this->booksMatrix(cash: true));
        $this->assertSame(['17.000', 0], [$this->sheet($both)['figures']['sale'], $this->sheet($both)['figures']['differ']]);
        $this->assertSame(['77.000', 0], [$this->sheet($both, co: $other->id)['figures']['sale'], $this->sheet($both, co: $other->id)['figures']['differ']]);
        $this->actingAs($this->clerk)->get("/company-books/statement/recorded_tax?company={$other->id}")->assertNotFound();
        $this->getJson("/api/mobile/v1/ops/books/statement/recorded_tax?company={$other->id}", $this->phone($this->clerk))->assertNotFound();
    }

    public function test_وكلُّ_الأبواب_تقول_الرقمَ_نفسَه(): void
    {
        $q = http_build_query($f = ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']);
        $this->actingAs($this->clerk)->get("/company-books/statement/recorded_tax?{$q}")->assertOk()->assertSee('17.000')->assertSee('مجموعُ ضريبة المبيعات المسجَّلة')->assertDontSee('واجبة السداد');
        $a = ReportRun::open($this->clerk, RecordedTax::SHEET, $f)?->answer();
        $this->assertSame(['17.000', '2.000', '0.250', '0'], [$a['headline']['value'], ...array_column($a['measures'], 'value')]);
        $this->assertSame($this->sheet()['figures'], $this->getJson("/api/mobile/v1/ops/books/statement/recorded_tax?{$q}", $this->phone($this->clerk))->assertOk()->json('data.statement.figures'));
        $this->clerk->role->forceFill(['flags' => [\App\Support\Ai\Ask\AskPolicy::FLAG => 1]])->save();
        $this->assertStringContainsString('17', (string) json_encode(AskTools::run('hub_run_report', ['report' => RecordedTax::SHEET, 'company' => (string) $this->co->id, 'period' => 'last_month'], $this->clerk->fresh())['measured'] ?? []));
        $csv = $this->actingAs($this->owner)->get("/company-books/export/recorded_tax?{$q}")->assertOk();
        $this->assertStringContainsString('17.000', $csv->streamedContent());
    }

    public function test_ولا_تُفتح_لمن_أُطفئت_له_أو_حُجبت_عنه_الضريبة(): void
    {
        $url = "/company-books/statement/recorded_tax?company={$this->co->id}&period=custom&from=2026-05-01&to=2026-05-31";
        $shut = function (User $u) use ($url) {
            $this->actingAs($u)->get($url)->assertNotFound();
            $this->getJson('/api/mobile/v1/ops/books/statement/recorded_tax?company=' . $this->co->id, $this->phone($u))->assertNotFound();
            $this->assertArrayNotHasKey(RecordedTax::SHEET, ReportCatalogue::runnableFor($u));
            $this->assertNull(ReportCatalogue::find($u, RecordedTax::SHEET));
        };
        $this->on($this->co->id, false);
        $shut($this->clerk);
        $this->on($this->co->id);
        $shut($this->hide('tax'));
        $this->actingAs($this->reader([$this->co->id], ['fin' => ['v' => 1]]))->get($url)->assertForbidden();
    }

    /** الضريبةُ المحجوبةُ لا تخرج من مقابلة أودو ولا من مراجعة الدفاتر */
    public function test_ولا_تخرج_الضريبةُ_المحجوبة_من_شاشات_المصدر(): void
    {
        $this->check([['key' => 'KWD|out_invoice|amount_tax', 'source' => '918273', 'mirror' => '18'], ['key' => 'KWD|out_invoice|amount_untaxed', 'source' => '300', 'mirror' => '290']], 'differs');
        $see = fn (User $u) => (string) json_encode([SourceQuality::rows($u, $this->co->id), SourceMonths::figures($u, $this->co->id)], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('918273', $see($this->clerk));
        $u = $this->hide('tax');
        $this->assertStringNotContainsString('918273', $see($u));
        $this->assertStringContainsString('300', $see($u));
        $this->assertStringNotContainsString('sales_tax', $see($u));
        $this->assertNull(SourceMonths::of($u, $this->co->id, 'sales_tax'));
    }

    /** كلُّ سطرٍ ومجموعٍ يفتح سطورَ دفتره، ومجموعُها هو الرقم */
    public function test_every_line_opens_the_entries_that_made_it(): void
    {
        $b = Books::for($this->clerk, $this->co->id);
        $opened = 0;
        foreach ($this->sheet()['lines'] as $l) {
            if (($l['open'] ?? null) === null) continue;
            $opened++;
            $e = \App\Support\Metrics\Books\LedgerEvidence::page($b, $l['open']);
            $sign = str_contains($l['open']['section'] ?? '', 'purchase') ? 1 : -1;
            $this->assertTrue(\Brick\Math\BigDecimal::of($e['total'])->multipliedBy($sign)->isEqualTo($l['amounts']['amount']), $l['label'] . ': ' . $e['total']);
            $this->actingAs($this->clerk)->get(route('companybooks.lines', ['company' => $this->co->id] + $l['open']))->assertOk();
        }
        $this->assertSame(8, $opened, 'أربعُ مجموعاتٍ وثلاثةُ مجاميع، وحسابُ الضريبة');
        // 5 أبريل، و5 + 10 + 3 − 1 − 2 + 0.250 في مايو، ثم سُدّد منها 12
        $left = fn () => collect($this->sheet()['lines'])->firstWhere('key', 'total:left')['amounts']['amount'];
        $this->assertSame('20.250', $left());
        $this->entry('2026-05-28', [[70, '12', '0'], [1, '0', '12']]);
        $this->assertSame('8.250', $left());

        $open = ['company' => $this->co->id, 'section' => 'tax:sale', 'from' => '2026-05-01', 'to' => '2026-05-31'];
        foreach ([['section' => 'tax:x'], ['section' => 'tax:sale:zz'], ['from' => '']] as $bad) $this->get(route('companybooks.lines', $bad + $open))->assertNotFound();
        $this->actingAs($this->hide('tax'))->get(route('companybooks.lines', $open))->assertNotFound();
        $this->on($this->co->id, false);
        $this->clerk->role->forceFill(['field_rules' => []])->save();
        $this->actingAs($this->clerk->fresh())->get(route('companybooks.lines', $open))->assertNotFound();
    }
}
