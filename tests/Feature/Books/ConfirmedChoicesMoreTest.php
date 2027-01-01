<?php

namespace Tests\Feature\Books;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Finance\Closing\ClosingBalances;
use App\Support\Finance\Closing\Closings;
use App\Support\Finance\Closing\PeriodLock;
use App\Support\Insights\Books\Choices\ChoiceDesk;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Choices\AccountRoles;
use App\Support\Metrics\Books\Choices\Confirmed;
use App\Support\Metrics\Books\Choices\TaxKinds;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\Books\Tax\RecordedTax;
use App\Support\Metrics\Books\Tax\TaxAgainstRate;
use App\Support\Metrics\DateRange;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\Feature\Mobile\MatchesMobileSpec;

/** B-020 وE-056 وE-070: أنواعُ الضرائب كلُّها، والأدوارُ الباقية، وشركتان في أودو لشركةٍ واحدة، وردودُ الجوال */
class ConfirmedChoicesMoreTest extends BooksCase
{
    use InteractsWithMobileAuth;
    use MatchesMobileSpec;

    private User $clerk;

    private User $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->story();
        foreach ([TaxKinds::FEATURE, AccountRoles::FEATURE, RecordedTax::FEATURE, Closings::FEATURE, ClosingBalances::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, $this->co->id, true, 'تجربة');
        $this->clerk = $this->person();
        $this->second = $this->person(['approve' => 1]);
    }

    private function person(array $flags = [], array $rules = [], array $entries = ['v' => 1, 'e' => 1]): User
    {
        return $this->reader([$this->co->id], array_replace($this->booksMatrix(cash: true), ['entries' => $entries]), ['flags' => $flags, 'field_rules' => $rules]);
    }

    private function settle(string $of, int $id, string $choice, ?OdooCompany $s = null): void
    {
        $r = ChoiceDesk::act($this->clerk, $this->co->id, $of, 'ask', ['key' => ($s ?? $this->src)->id . ':' . $id, 'choice' => $choice]);
        $this->assertSame('asked', $r['code'], "{$id} {$choice}: {$r['why']}");
        $this->assertSame('confirmed', ChoiceDesk::act($this->second, $this->co->id, $of, 'confirm', ['id' => $this->waiting()])['code']);
    }

    private function waiting(): string
    {
        return (string) DB::table(Confirmed::TABLE)->where('state', 'asked')->value('id');
    }

    private function books(?User $u = null): Books
    {
        return Books::for($u ?? $this->clerk, $this->co->id);
    }

    private function may(): DateRange
    {
        return DateRange::of('2026-05-01', '2026-05-31');
    }

    /** @return array<string, mixed> */
    private function evidence(array $open, ?User $u = null): array
    {
        return (array) LedgerEvidence::page($this->books($u), $open);
    }

    private function tax(int $id, string $side, ?string $shape, ?string $rate): void
    {
        DB::table('odoo_taxes')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_company_id' => $this->src->id, 'odoo_id' => $id, 'name' => "ضريبة {$id}", 'side' => $side, 'shape' => $shape, 'rate' => $rate]);
    }

    /** سطرُ ضريبةٍ في حساب الضريبة ٧٠ */
    private function taxLine(int $tax, string $d, string $c, ?string $base, string $group = 'أساسية'): array
    {
        return [70, $d, $c, ['tax_odoo_id' => $tax, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => $group, 'tax_base' => $base, 'tax_share_odoo_id' => 1]];
    }

    /** لكلِّ جانبٍ وشكلٍ قائمتُه: ما فيها يُعتمد، وما ليس فيها يُرفض */
    public function test_every_kind_of_tax_is_offered_only_where_odoo_allows_it_and_each_can_be_confirmed(): void
    {
        $sale = ['standard', 'reduced', 'reverse_charge', 'withholding'];
        $buy = ['recoverable', 'non_recoverable', 'reverse_charge', 'withholding'];
        $zero = ['zero_rated', 'exempt', 'out_of_scope', 'reverse_charge'];
        $of = [[1, 'sale', 'percent', '5', $sale], [2, 'purchase', 'percent', '5', $buy], [3, 'sale', 'percent', '0', $zero], [4, 'purchase', 'percent', '0', $zero], [5, 'sale', 'division', '10', $sale],
            [6, 'sale', 'fixed', '3', ['standard', 'reduced', 'withholding']], [7, 'purchase', 'fixed', '3', ['recoverable', 'non_recoverable', 'withholding']], [8, 'sale', 'group', null, []], [9, 'sale', 'percent', null, []], [10, 'sale', 'code', '5', []]];
        foreach ($of as [$id, $side, $shape, $rate]) $this->tax($id, $side, $shape, $rate);
        $used = [];
        foreach ($of as [$id, , , , $may]) {
            foreach ($may as $choice) $this->settle('tax', $id, $choice);
            $used += array_flip($may);
            foreach (array_diff(array_keys(TaxKinds::names()), $may) as $no) {
                $this->assertSame('choice', ChoiceDesk::act($this->clerk, $this->co->id, 'tax', 'ask', ['key' => $this->src->id . ':' . $id, 'choice' => $no])['code'], "{$id} {$no}");
            }
            $this->assertSame($may === [] ? null : end($may), (Confirmed::of($this->books(), TaxKinds::class)[$this->src->id . ':' . $id] ?? null)?->choice);
        }
        $this->assertEqualsCanonicalizing(array_keys(TaxKinds::names()), array_keys($used), 'لا تصنيفَ في القائمة لا تصل إليه ضريبة');
        $this->settle('tax', 1, Confirmed::NONE);
        $row = collect(ChoiceDesk::state($this->clerk, $this->books(), 'tax')['rows'])->firstWhere('key', $this->src->id . ':1');
        $this->assertSame([null, null], [$row['choice'], $row['lapsed']]);
    }

    /**
     * باليد: «من السعر» ١٠٪ على أساس ٩٠ = ٩٠ × ١٠ ÷ ٩٠ = ١٠، وسُجّل ١٠. والمشترياتُ ٥٪ من ٢٠٠ = ١٠ وسُجّل ١٢، فالفرقُ ٢. ومرتجعُها ٥٪ من ٤٠ = ٢.
     * والتكليفُ العكسيُّ سطراه يتقاصّان فلا يُقابَل، ومجموعُه صفرٌ مسجَّل.
     */
    public function test_shapes_and_sides_against_the_rate_by_hand(): void
    {
        $this->account(70, '2300', 'ضريبة', 'liability_current');
        $this->tax(1, 'sale', 'division', '10');
        $this->tax(2, 'purchase', 'percent', '5');
        $this->tax(3, 'purchase', 'percent', '5');
        $this->entry('2026-05-02', [$this->taxLine(1, '0', '10', '90')], ['move_type' => 'out_invoice']);
        $this->entry('2026-05-03', [$this->taxLine(2, '12', '0', '200')], ['move_type' => 'in_invoice']);
        $this->entry('2026-05-04', [$this->taxLine(2, '0', '2', '40')], ['move_type' => 'in_refund']);
        $this->entry('2026-05-05', [$this->taxLine(3, '5', '0', '100'), $this->taxLine(3, '0', '5', '100')], ['move_type' => 'in_invoice']);
        foreach ([[1, 'reduced'], [2, 'recoverable'], [3, 'reverse_charge']] as [$id, $as]) $this->settle('tax', $id, $as);
        $of = TaxAgainstRate::of($this->books(), $this->may());
        $at = fn (int $id) => array_values(array_intersect_key($of[$this->src->id . ':' . $id], array_flip(['recorded', 'expected', 'difference', 'off'])));
        $this->assertSame(['10.000', '10.000', '0.000', 0], $at(1));
        $this->assertSame(['10.000', '8.000', '2.000', 1], $at(2));
        $this->assertSame(['0.000', null, null, 0], $at(3));
        $this->assertStringContainsString('تكليفٌ عكسيّ', (string) $of[$this->src->id . ':3']['why']);
        $this->assertSame(['recoverable' => '10.000', 'reduced' => '10.000', 'reverse_charge' => '0.000'], collect(TaxAgainstRate::byKind($this->books(), $of))->sortKeys()->all());
    }

    public function test_a_tax_is_proposed_by_one_and_confirmed_by_another_on_the_web_and_a_changed_one_asks_again(): void
    {
        $this->tax(1, 'sale', 'percent', '5');
        $in = ['company' => $this->co->id, 'of' => 'tax'];
        $this->actingAs($this->clerk)->post('/company-books/choices', $in + ['do' => 'ask', 'key' => $this->src->id . ':1', 'choice' => 'standard'])->assertSessionHas('ok');
        // الاسمُ ثم ما يُعرض عنها (داخلةٌ في السعر): كلاهما ممّا رآه من اقترح
        foreach ([['name' => 'ضريبةٌ أخرى'], ['included' => true]] as $change) {
            $was = (array) DB::table('odoo_taxes')->where('odoo_id', 1)->first(array_keys($change));
            DB::table('odoo_taxes')->where('odoo_id', 1)->update($change);
            $asked = collect(ChoiceDesk::state($this->second, $this->books($this->second), 'tax')['rows'])->firstWhere('key', $this->src->id . ':1')['asked'];
            $this->assertSame([false, true], [$asked['confirm'], $asked['refuse']]);
            $this->assertStringContainsString('تبدّل في أودو', (string) $asked['why']);
            $this->actingAs($this->second)->identityConfirmed()->post('/company-books/choices', $in + ['do' => 'confirm', 'id' => $this->waiting()])->assertSessionHas('err');
            DB::table('odoo_taxes')->where('odoo_id', 1)->update($was);
        }
        $this->assertSame([], Confirmed::of($this->books(), TaxKinds::class));
        $this->actingAs($this->second)->identityConfirmed()->post('/company-books/choices', $in + ['do' => 'confirm', 'id' => $this->waiting()])->assertSessionHas('ok');
        // وبعد الاعتماد: إعادةُ التسمية وحدَها لا تُسقطه، فالرقمُ والنسبةُ والجانبُ هي هي
        DB::table('odoo_taxes')->where('odoo_id', 1)->update(['name' => 'الأساسيّة']);
        $this->assertCount(1, Confirmed::of($this->books(), TaxKinds::class));
    }

    /** باليد، مايو: التشغيل ٣٠٠ − ١٥٠ = ١٥٠. التمويل: ٢٠٠٠ رأسُ مالٍ − ٣٥٠ جاري شريك − ٦٠٠ توزيعات = ١٠٥٠. والصافي ١٢٠٠ */
    public function test_capital_partner_account_and_dividends_by_hand(): void
    {
        $this->account(83, '2450', 'جاري الشريك', 'liability_current');
        $this->account(84, '3300', 'أرباحٌ موزّعة', 'equity_retained');
        $this->entry('2026-05-06', [[10, '2000', '0'], [30, '0', '2000']]);
        $this->entry('2026-05-07', [[83, '350', '0'], [10, '0', '350']]);
        $this->entry('2026-05-08', [[84, '600', '0'], [10, '0', '600']]);
        $was = Statements::cashFlow($this->books(), $this->may())['figures'];
        foreach ([[30, 'owner_capital'], [83, 'owner_current'], [84, 'dividends']] as [$id, $role]) $this->settle('role', $id, $role);
        $c = Statements::cashFlow($this->books(), $this->may());
        $this->assertSame(['1200.000', '150.000', '1050.000'], [$c['figures']['net'], $c['figures']['operating'], $c['figures']['financing']]);
        $this->assertSame([$was['opening'], $was['net'], $was['closing']], [$c['figures']['opening'], $c['figures']['net'], $c['figures']['closing']]);
        $by = collect($c['lines'])->keyBy('key');
        $this->assertSame(['2000.000', '-350.000', '-600.000'], array_map(fn ($r) => $by["from:role:{$r}"]['amounts']['amount'], ['owner_capital', 'owner_current', 'dividends']));
        $this->assertSame(['-2000.000', '350.000', '600.000'], array_map(fn ($r) => $this->evidence($by["from:role:{$r}"]['open'])['total'], ['owner_capital', 'owner_current', 'dividends']));
    }

    /** كلُّ رابطٍ لم يعد وراءه ما كان: حالٌ وسبب، لا «٠٫٠٠٠» */
    public function test_no_link_answers_zero_for_what_it_cannot_show(): void
    {
        $this->account(70, '2300', 'ضريبة', 'liability_current');
        $this->account(80, '2400', 'بنك الخليج', 'liability_non_current');
        $this->entry('2026-05-06', [[10, '5000', '0'], [80, '0', '5000']]);
        $this->entry('2026-05-09', [[12, '5', '0'], $this->taxLine(1, '0', '5', '100')], ['move_type' => 'out_invoice']);
        $unknown = function (array $open, string $code, ?User $u = null) {
            $e = $this->evidence($open, $u);
            $this->assertSame([$code, null, 0], [$e['state'], $e['total'], $e['rows']->total()], json_encode($open));
            $this->assertNotSame('', (string) $e['reason']);
        };
        $month = ['from' => '2026-05-01', 'to' => '2026-05-31'];
        $kind = ['section' => 'kind:liability_non_current', 'cash' => '1'] + $month;
        $role = ['section' => 'role:loan_received', 'cash' => '1'] + $month;
        $unknown($role, 'link_stale');
        $this->assertSame('-5000.000', $this->evidence($kind)['total']);
        $this->settle('role', 80, 'loan_received');
        $this->assertSame('-5000.000', $this->evidence($role)['total']);
        $unknown($kind, 'link_stale');
        $unknown(['account' => $this->src->id . ':4040', 'to' => '2026-05-31'], 'link_stale');
        $this->assertNull(LedgerEvidence::page($this->books(), ['account' => Str::uuid() . ':10', 'to' => '2026-05-31']));
        // حسابٌ في الدليل بلا سطرٍ رصيدُه صفرٌ حقّاً
        $this->account(99, '9900', 'جديد', 'expense');
        $this->assertSame(['ok', '0.000'], [$this->evidence(['account' => $this->src->id . ':99', 'to' => '2026-05-31'])['state'], $this->evidence(['account' => $this->src->id . ':99', 'to' => '2026-05-31'])['total']]);
        // مجموعةُ ضريبةٍ تبدّل اسمُها في أودو، ثم دفترٌ لم يُقرأ بأسماء الضرائب
        $group = collect(RecordedTax::of($this->books(), $this->may())['lines'])->first(fn ($l) => str_starts_with($l['key'], 'group:sale:'))['open'];
        $this->assertSame('-5.000', $this->evidence($group)['total']);
        DB::table('odoo_ledger_lines')->where('tax_odoo_id', 1)->update(['tax_group_name' => 'المخفّضة']);
        $unknown($group, 'link_stale');
        DB::table('odoo_sync_cursors')->where('entity', 'like', 'ledger%')->update(['transform_version' => 1, 'complete_version' => 1]);
        $unknown(['section' => 'tax:sale'] + $month, 'never_synced');
        DB::table('odoo_sync_cursors')->where('entity', 'like', 'ledger%')->update(['transform_version' => 3, 'complete_version' => 3]);
        // وما اعتُمد ثم تبدّل نوعُه سقط
        DB::table('odoo_accounts')->where('odoo_id', 80)->update(['kind' => 'liability_current']);
        $unknown($role, 'link_stale');
        $this->actingAs($this->clerk)->get('/company-books/lines?' . http_build_query(['company' => $this->co->id] + $role))->assertOk()->assertSee('مجهولٌ لا صفر');
        $this->actingAs($this->clerk)->get('/company-books/aging?' . http_build_query(['company' => $this->co->id, 'party' => Str::uuid() . ':7']))->assertNotFound();
    }

    /** منه حسابان بالدور نفسِه، وأحدُهما من نوعٍ فيه ضريبةٌ محجوبة: المجموعُ الناقصُ يقول إنه ناقص */
    public function test_a_role_partly_hidden_says_its_total_is_short(): void
    {
        $this->account(70, '2300', 'ضريبة', 'liability_current');
        $this->account(80, '2400', 'قرضٌ قصير', 'liability_current');
        $this->account(85, '2500', 'قرضٌ طويل', 'liability_non_current');
        $this->entry('2026-05-06', [[10, '5000', '0'], [80, '0', '5000']]);
        $this->entry('2026-05-07', [[10, '900', '0'], [85, '0', '900']]);
        $this->entry('2026-05-09', [[10, '5', '0'], $this->taxLine(1, '0', '5', '100')], ['move_type' => 'out_invoice']);
        foreach ([80, 85] as $id) $this->settle('role', $id, 'loan_received');
        $open = ['section' => 'role:loan_received', 'cash' => '1', 'from' => '2026-05-01', 'to' => '2026-05-31'];
        $this->assertSame(['-5900.000', []], [$this->evidence($open)['total'], $this->evidence($open)['notes']]);
        $e = $this->evidence($open, $this->person(rules: ['fin' => ['tax' => 'hide']]));
        $this->assertSame('-900.000', $e['total']);
        $this->assertStringContainsString('ينقصه', implode(' ', $e['notes']));
    }

    /**
     * شركتان في أودو لهذه الشركة في الحساب نفسِه، وثالثةٌ في حسابٍ آخر، وحسابُ القرض ٨٠ في كلٍّ: ٥٠٠٠ و٧٠٠ و٩٠.
     * القولُ يسري على ما يتشارك الحساب: التمويل ٥٧٠٠، وما في الآخر يبقى في التشغيل.
     */
    public function test_two_units_in_one_account_share_what_is_said_and_another_account_does_not(): void
    {
        $two = $this->source($this->co, 'KWD', 2, $this->src->connection_id);
        $far = $this->source($this->co, 'KWD');
        foreach ([$two, $far] as $s) {
            $this->booksOn($this->co, $s, '2026-06-15 06:00:00');
            $this->chart($s);
        }
        foreach ([[$this->src, '5000'], [$two, '700'], [$far, '90']] as [$s, $x]) {
            $this->account(80, '2400', 'قرض', 'liability_current', $s);
            $this->entry('2026-05-06', [[10, $x, '0'], [80, '0', $x]], [], $s);
        }
        $this->settle('role', 80, 'loan_received', $two);
        $c = Statements::cashFlow($this->books(), $this->may());
        $this->assertSame(['5940.000', '240.000', '5700.000'], [$c['figures']['net'], $c['figures']['operating'], $c['figures']['financing']]);
        $open = fn (string $k) => $this->evidence(collect($c['lines'])->firstWhere('key', $k)['open']);
        $this->assertSame(['-5700.000', 2], [$open('from:role:loan_received')['total'], $open('from:role:loan_received')['rows']->total()]);
        $kind = $open('from:liability_current');
        $this->assertSame(['-90.000', 1], [$kind['total'], $kind['rows']->total()]);
        $this->assertStringContainsString('اعتُمد دورُها', implode(' ', $kind['notes']));
    }

    private function close(string $through = '2026-05-31'): string
    {
        $this->assertTrue(Closings::act($this->clerk, $this->co->id, 'ask', ['through' => $through])['ok']);
        $id = (string) DB::table(PeriodLock::TABLE)->where('state', 'asked')->value('id');
        $this->assertTrue(Closings::act($this->second, $this->co->id, 'approve', ['id' => $id])['ok']);

        return $id;
    }

    public function test_a_closing_that_did_not_balance_and_a_source_linked_later_are_said_on_every_page_and_phone(): void
    {
        $this->entry('2026-05-25', [[60, '50', '0']]);
        $id = $this->close();
        $this->assertSame(0, DB::table(ClosingBalances::VERSIONS)->where('off_by', '<>', 50)->count());
        $two = $this->source($this->co, 'KWD', 2, $this->src->connection_id);
        $two->update(['name' => 'فرعُ الجهراء']);
        $this->booksOn($this->co, $two, '2026-06-15 06:00:00');
        $this->chart($two);
        $this->entry('2026-01-05', [[10, '700', '0'], [30, '0', '700']], [], $two);
        $this->entry('2026-05-26', [[60, '1', '0'], [10, '0', '1']]);
        $p = (array) ClosingBalances::page($this->second, $this->co->id, $id);
        $this->assertSame(['50.000', true, ['فرعُ الجهراء'], 2], [$p['off_by'], $p['intact'], $p['unmeasured'], count($p['differs'])]);
        $this->actingAs($this->second)->get("/finance-closing/{$id}/balances")->assertOk()->assertSee('لم تتوازن')->assertSee('50.000')->assertSee('فرعُ الجهراء');
        $this->actingAs($this->second)->get('/finance-closing?company=' . $this->co->id)->assertOk()->assertSee('الدفاترُ لم تتوازن يومَها');
        // نسخةٌ ثانيةٌ بعد إعادة الفتح تقيس الشركتين: لا تُقابَل الجديدةُ بصفر
        $this->assertTrue(Closings::act($this->second, $this->co->id, 'reopen', ['id' => $id, 'text' => 'تصحيح'])['ok']);
        $next = $this->close();
        $n = (array) ClosingBalances::page($this->second, $this->co->id, $next);
        $this->assertSame([['number' => 1, 'count' => 2], true, [], []], [$n['before'], $n['before_partial'], $n['unmeasured'], $n['differs']]);

        app('auth')->forgetGuards();
        $h = $this->bearer($this->mobileLogin($this->second)['access_token']);
        $r = $this->assertMatchesSpec('mobile.ops.closing.balances', $this->withHeaders($h)->getJson("/api/mobile/v1/ops/closing/{$id}/balances")->assertOk())->json('data');
        $this->assertSame(['50.000', ['فرعُ الجهراء']], [$r['off_by'], $r['unmeasured']]);
        $this->assertStringContainsString('لم تتوازن', $r['note']);
        $this->assertSame([false, false], array_column($this->withHeaders($h)->getJson('/api/mobile/v1/ops/closing?company=' . $this->co->id)->assertOk()->json('data.history'), 'balanced'));
        $this->withHeaders($h)->getJson('/api/mobile/v1/ops/closing/' . Str::uuid() . '/balances')->assertNotFound();
        // من حُجب عنه رصيدُ البنوك لا يصله الفرقُ رقماً
        app('auth')->forgetGuards();
        $blind = $this->reader([$this->co->id], array_replace($this->booksMatrix(), ['entries' => ['v' => 1, 'e' => 1]]));
        $x = $this->withHeaders($this->bearer($this->mobileLogin($blind)['access_token']))->getJson("/api/mobile/v1/ops/closing/{$id}/balances");
        $this->assertStringNotContainsString('50.000', (string) $x->getContent());
        app('auth')->forgetGuards();
        $none = $this->reader([$this->co->id], ['tasks' => ['v' => 1]]);
        $this->withHeaders($this->bearer($this->mobileLogin($none)['access_token']))->getJson("/api/mobile/v1/ops/closing/{$id}/balances")->assertForbidden();
    }

    /** الشركةُ التي أُخذت منها النسخةُ خرجت ولا رصيدَ لها فيها: لا يُقال «بلا فرق» */
    public function test_a_measured_source_without_balances_that_left_makes_now_unknown(): void
    {
        $two = $this->source($this->co, 'KWD', 2, $this->src->connection_id);
        $this->booksOn($this->co, $two, '2026-06-15 06:00:00');
        $this->chart($two);
        $id = $this->close();
        $this->assertSame([], ((array) ClosingBalances::page($this->second, $this->co->id, $id))['differs']);
        $two->update(['company_id' => $this->company('باء')->id]);
        $p = (array) ClosingBalances::page($this->second, $this->co->id, $id);
        $this->assertNull($p['differs']);
        $this->assertStringContainsString('لم تعد مربوطة', (string) $p['now']);
    }

    public function test_the_phone_answers_each_case_with_its_status(): void
    {
        $this->account(80, '2400', 'بنك الخليج', 'liability_current');
        $this->tax(1, 'sale', 'percent', '5');
        $url = '/api/mobile/v1/ops/books/choices';
        $n = 0;
        $as = function (User $u) {
            app('auth')->forgetGuards();

            return $this->bearer($this->mobileLogin($u)['access_token']);
        };
        $post = function (array $h, array $in, int $status) use ($url, &$n) {
            $r = $this->withHeaders($h + ['Idempotency-Key' => 'c' . ++$n])->postJson($url, $in + ['company' => $this->co->id]);
            $this->assertSame($status, $r->getStatusCode(), $n . ': ' . $r->getContent());

            return $r;
        };
        $key = ['key' => $this->src->id . ':80'];
        $clerk = $as($this->clerk);
        foreach (['role', 'tax'] as $of) $this->assertMatchesSpec('mobile.ops.books.choices', $this->withHeaders($clerk)->getJson("{$url}?of={$of}")->assertOk());
        $this->withHeaders($clerk)->getJson($url . '?of=role&company=' . Str::uuid())->assertNotFound();
        $this->withHeaders($clerk)->getJson($url . '?of=nothing')->assertNotFound();
        $post($clerk, ['of' => 'role', 'do' => 'ask', 'choice' => 'loan_given'] + $key, 422);
        $post($clerk, ['of' => 'role', 'do' => 'jump'] + $key, 422);
        $post($clerk, ['of' => 'role', 'do' => 'ask', 'key' => Str::uuid() . ':80', 'choice' => 'loan_received'], 404);
        $this->assertSame('asked', $this->assertMatchesSpec('mobile.ops.books.choices.act', $post($clerk, ['of' => 'role', 'do' => 'ask', 'choice' => 'loan_received'] + $key, 200))->json('data.state'));
        $post($clerk, ['of' => 'role', 'do' => 'ask', 'choice' => 'loan_received'] + $key, 409);
        $post($clerk, ['of' => 'role', 'do' => 'confirm', 'id' => $this->waiting()], 403);
        $this->assertMatchesSpec('mobile.ops.books.choices', $this->withHeaders($clerk)->getJson("{$url}?of=role")->assertOk());

        $second = $as($this->second);
        $sure = ['of' => 'role', 'do' => 'confirm', 'id' => $this->waiting()];
        $this->assertSame('action:entries:books_choice', $post($second, $sure, 428)->json('details.purpose'));
        $this->withHeaders($second)->postJson('/api/mobile/v1/auth/step-up', ['purpose' => 'action:entries:books_choice', 'credential' => 'Secret!2026x'])->assertOk();
        DB::table('odoo_accounts')->where('odoo_id', 80)->update(['name' => 'أماناتُ موظفين']);
        $post($second, $sure, 409);
        $row = $this->withHeaders($second)->getJson("{$url}?of=role")->json('data.items.0.asked');
        $this->assertSame(false, $row['confirm']);
        DB::table('odoo_accounts')->where('odoo_id', 80)->update(['name' => 'بنك الخليج']);
        $this->assertSame('confirmed', $post($second, $sure, 200)->json('data.state'));
        $post($second, $sure, 409);
        $this->assertMatchesSpec('mobile.ops.books.choices', $this->withHeaders($second)->getJson("{$url}?of=role")->assertOk());

        // رابطُ الدور لمن حُجب عنه يقول سببَه على الجوال أيضاً
        $open = http_build_query(['company' => $this->co->id, 'section' => 'role:dividends', 'cash' => '1', 'from' => '2026-05-01', 'to' => '2026-05-31']);
        $e = $this->assertMatchesSpec('mobile.ops.books.lines', $this->withHeaders($second)->getJson('/api/mobile/v1/ops/books/lines?' . $open)->assertOk())->json('data');
        $this->assertSame(['link_stale', null], [$e['state'], $e['total']]);

        $blind = $as($this->person(rules: ['fin' => ['tax' => 'hide']]));
        $post($blind, ['of' => 'tax', 'do' => 'ask', 'key' => $this->src->id . ':1', 'choice' => 'standard'], 404);
        $this->withHeaders($blind)->getJson("{$url}?of=tax")->assertNotFound();
        $none = $as($this->reader([$this->co->id], ['tasks' => ['v' => 1]]));
        $this->withHeaders($none)->getJson($url)->assertForbidden();
        $post($none, ['of' => 'role', 'do' => 'ask', 'choice' => 'loan_received'] + $key, 403);
    }
}
