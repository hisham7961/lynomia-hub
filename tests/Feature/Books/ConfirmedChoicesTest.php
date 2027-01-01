<?php

namespace Tests\Feature\Books;

use App\Models\Mirror\OdooCompany;
use App\Models\User;
use App\Support\Insights\Books\Choices\ChoiceDesk;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Choices\AccountRoles;
use App\Support\Metrics\Books\Choices\Confirmed;
use App\Support\Metrics\Books\Choices\TaxKinds;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\Books\Tax\TaxAgainstRate;
use App\Support\Metrics\DateRange;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;

/** B-020 · E-056: يختار شخصٌ ويعتمد ثانٍ، ولا يسري قبله شيء. والفرقُ يُعرض ولا يُصحَّح، وصافي النقد لا يتبدّل */
class ConfirmedChoicesTest extends BooksCase
{
    use InteractsWithMobileAuth;

    private User $clerk;

    private User $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->story();
        $this->account(70, '2300', 'ضريبة', 'liability_current');
        $this->account(80, '2400', 'بنك الخليج', 'liability_current');
        $this->account(81, '1400', 'سلفة', 'asset_current');
        $this->entry('2026-05-06', [[10, '5000', '0'], [80, '0', '5000']]);
        $this->entry('2026-05-07', [[81, '120', '0'], [10, '0', '120']]);
        foreach ([TaxKinds::FEATURE, AccountRoles::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, $this->co->id, true, 'تجربة');
        $this->clerk = $this->person();
        $this->second = $this->person(['approve' => 1]);
    }

    private function person(array $flags = [], array $entries = ['v' => 1, 'e' => 1], array $rules = []): User
    {
        return $this->reader([$this->co->id], array_replace($this->booksMatrix(cash: true), ['entries' => $entries]), ['flags' => $flags, 'field_rules' => $rules]);
    }

    private function tax(int $id, ?string $shape, ?string $rate, string $side = 'sale', ?OdooCompany $s = null): void
    {
        $s ??= $this->src;
        DB::table('odoo_taxes')->insert(['id' => (string) Str::uuid(), 'connection_id' => $s->connection_id, 'odoo_company_id' => $s->id, 'odoo_id' => $id, 'name' => "ضريبة {$id}", 'side' => $side, 'shape' => $shape, 'rate' => $rate]);
    }

    private function key(int $id, ?OdooCompany $s = null): string
    {
        return ($s ?? $this->src)->id . ':' . $id;
    }

    private function ask(string $of, int $id, string $choice, ?User $u = null): array
    {
        return ChoiceDesk::act($u ?? $this->clerk, $this->co->id, $of, 'ask', ['key' => $this->key($id), 'choice' => $choice]);
    }

    private function waiting(): string
    {
        return (string) DB::table(Confirmed::TABLE)->where('state', 'asked')->value('id');
    }

    private function decide(string $of, string $do = 'confirm', ?User $u = null, ?string $text = null): array
    {
        return ChoiceDesk::act($u ?? $this->second, $this->co->id, $of, $do, ['id' => $this->waiting(), 'text' => $text]);
    }

    private function settle(string $of, int $id, string $choice): void
    {
        $this->assertSame('asked', $this->ask($of, $id, $choice)['code']);
        $this->assertSame('confirmed', $this->decide($of)['code']);
    }

    private function books(?User $u = null): Books
    {
        return Books::for($u ?? $this->clerk, $this->co->id);
    }

    private function may(): DateRange
    {
        return DateRange::of('2026-05-01', '2026-05-31');
    }

    /** @return array<string, string> */
    private function cash(?User $u = null): array
    {
        return collect(Statements::cashFlow($this->books($u), $this->may())['lines'])->filter(fn ($l) => isset($l['amounts']['amount']))->mapWithKeys(fn ($l) => [$l['key'] => $l['amounts']['amount']])->all();
    }

    public function test_a_loan_moves_to_financing_only_after_a_second_person_and_the_net_stays(): void
    {
        $was = $this->cash();
        $this->assertSame('5000.000', $was['from:liability_current']);
        $this->assertArrayNotHasKey('total:financing', $was);
        $this->assertSame('asked', $this->ask('role', 80, 'loan_received')['code']);
        $this->assertSame($was, $this->cash(), 'الاقتراحُ وحدَه لا يبدّل رقماً');
        $this->assertSame('confirmed', $this->decide('role')['code']);
        $now = $this->cash();
        $this->assertSame(['5000.000', '5000.000'], [$now['from:role:loan_received'], $now['total:financing']]);
        $this->assertArrayNotHasKey('from:liability_current', $now);
        $this->assertSame([$was['net'], $was['opening'], $was['closing']], [$now['net'], $now['opening'], $now['closing']]);
        $this->settle('role', 81, 'loan_given');
        $this->assertSame('-120.000', $this->cash()['total:investing']);
        // والسطورُ خلف كلِّ رقمٍ مجموعُها هو
        foreach (Statements::cashFlow($this->books(), $this->may())['lines'] as $l) {
            if ($l['open'] === null || ! str_starts_with($l['key'], 'from:')) continue;
            $page = LedgerEvidence::page($this->books(), $l['open']);
            $this->assertSame((float) $l['amounts']['amount'], -(float) $page['total'], $l['key']);
        }
    }

    public function test_never_one_person_even_the_owner_and_the_right_comes_first(): void
    {
        $this->assertSame('asked', $this->ask('role', 80, 'loan_received', $this->owner)['code']);
        $this->assertSame('second', $this->decide('role', u: $this->owner)['code']);
        $this->second->forceFill(['password_set_by' => $this->owner->id])->saveQuietly();
        $this->assertSame('second', $this->decide('role', u: $this->second->fresh())['code'], 'حسابان بيد شخصٍ واحد');
        $this->second->forceFill(['password_set_by' => null])->saveQuietly();
        $this->assertSame('forbidden', $this->decide('role', u: $this->clerk)['code']);
        $this->assertSame('forbidden', $this->decide('role', 'withdraw')['code']);
        $this->assertSame('text', $this->decide('role', 'refuse')['code']);
        $this->assertSame('open', $this->ask('role', 80, 'dividends')['code']);
        $this->assertSame('refused', $this->decide('role', 'refuse', text: 'ليس قرضاً')['code']);
        $this->assertSame([], Confirmed::of($this->books(), AccountRoles::class));
        $this->assertSame('forbidden', $this->ask('role', 80, 'loan_received', $this->person([], ['v' => 1]))['code']);
        // ما لا يقبله نوعُ الحساب: قرضٌ في حساب إيراد، ودورٌ لحساب النقد
        foreach ([[40, 'loan_received'], [10, 'owner_current'], [80, 'loan_given'], [80, 'standard']] as [$id, $choice]) $this->assertSame('choice', $this->ask('role', $id, $choice)['code']);
        $this->assertSame(1, DB::table(Confirmed::TABLE)->count(), 'وما رُفض باقٍ في السجلّ');
        $this->assertSame([ChoiceDesk::AUDIT_ASKED, ChoiceDesk::AUDIT_REFUSED], DB::table('audits')->whereIn('action', [ChoiceDesk::AUDIT_ASKED, ChoiceDesk::AUDIT_REFUSED])->orderBy('id')->pluck('action')->all());
    }

    public function test_what_odoo_changes_later_lapses_and_what_is_confirmed_stands_until_replaced(): void
    {
        $this->settle('role', 80, 'loan_received');
        $this->assertSame('same', $this->ask('role', 80, 'loan_received')['code']);
        $this->assertSame('asked', $this->ask('role', 80, 'dividends')['code']);
        $this->assertSame('loan_received', AccountRoles::of($this->books())[$this->key(80)], 'المعتمدُ سارٍ حتى يُعتمد غيرُه');
        $this->assertSame('confirmed', $this->decide('role')['code']);
        $this->assertSame('dividends', AccountRoles::of($this->books())[$this->key(80)]);
        $this->assertSame(['confirmed', 'replaced'], DB::table(Confirmed::TABLE)->orderBy('state')->pluck('state')->all());
        // بين الاقتراح والاعتماد تبدّل النوع
        $this->assertSame('asked', $this->ask('role', 80, 'owner_current')['code']);
        DB::table('odoo_accounts')->where('odoo_id', 80)->update(['kind' => 'liability_non_current']);
        $this->assertSame('moved', $this->decide('role')['code']);
        $this->assertSame([], AccountRoles::of($this->books()), 'وما اعتُمد على نوعٍ تبدّل لا يسري');
        $row = collect(ChoiceDesk::state($this->clerk, $this->books(), 'role')['rows'])->firstWhere('key', $this->key(80));
        $this->assertSame([null, 'توزيعات الأرباح'], [$row['choice'], $row['lapsed']]);
        $this->assertSame('withdrawn', $this->decide('role', 'withdraw', $this->clerk)['code']);
    }

    public function test_recorded_tax_against_its_rate_shows_a_difference_and_changes_nothing(): void
    {
        $this->tax(1, 'percent', '5');
        $this->tax(2, 'fixed', '3');
        $this->tax(3, 'percent', '5', 'purchase');
        $this->tax(5, 'percent', '0');
        $line = fn (int $tax, string $d, string $c, ?string $base, ?int $share = 1) => [70, $d, $c, ['tax_odoo_id' => $tax, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أساسية', 'tax_base' => $base, 'tax_share_odoo_id' => $share]];
        $this->entry('2026-05-02', [$line(1, '0', '5', '100')], ['move_type' => 'out_invoice']);
        $this->entry('2026-05-03', [$line(1, '0', '12', '200')], ['move_type' => 'out_invoice']);           // ينبغي ١٠
        $this->entry('2026-05-04', [$line(1, '1', '0', '20')], ['move_type' => 'out_refund']);
        $this->entry('2026-05-05', [$line(2, '0', '3', '100')], ['move_type' => 'out_invoice']);
        $this->entry('2026-05-06', [$line(3, '2.5', '0', '100', 1), $line(3, '2.5', '0', '100', 2)], ['move_type' => 'in_invoice']);   // حصّتان وأساسٌ واحد
        $this->entry('2026-05-07', [$line(5, '0', '0', null)], ['move_type' => 'out_invoice']);
        $lines = DB::table('odoo_ledger_lines')->orderBy('odoo_id')->get(['odoo_id', 'debit', 'credit'])->toArray();
        $of = TaxAgainstRate::of($this->books(), $this->may());
        $this->assertSame(['16.000', 3, '14.000', '2.000', 1, null], array_values($of[$this->key(1)]));
        $this->assertNull($of[$this->key(2)]['expected']);
        $this->assertNotNull($of[$this->key(2)]['why']);
        $this->assertSame(['5.000', 1, '5.000', '0.000', 0, null], array_values($of[$this->key(3)]));
        $this->assertNull($of[$this->key(5)]['expected'], 'بلا أساسٍ مجهولٌ لا صفر');
        // ما نسبتُه صفرٌ لا يُقال إنه أساسيّ، وما نسبتُه خمسةٌ لا يُقال إنه معفى
        $this->assertSame('choice', $this->ask('tax', 5, 'standard')['code']);
        $this->assertSame('choice', $this->ask('tax', 1, 'exempt')['code']);
        $this->settle('tax', 1, 'standard');
        $this->assertSame(['none' => '8.000', 'standard' => '16.000'], collect(TaxAgainstRate::byKind($this->books(), $of))->sortKeys()->all());
        $this->assertEquals($lines, DB::table('odoo_ledger_lines')->orderBy('odoo_id')->get(['odoo_id', 'debit', 'credit'])->toArray());
        $this->actingAs($this->clerk)->get('/company-books/choices?of=tax&company=' . $this->co->id)->assertOk()->assertSee('ضريبة 1')->assertSee('النسبة الأساسيّة')->assertSee('لا تُقابَل');
        // ونسبةٌ تبدّلت في أودو تُسقط ما اعتُمد عليها
        DB::table('odoo_taxes')->where('odoo_id', 1)->update(['rate' => '10']);
        $this->assertSame([], Confirmed::of($this->books(), TaxKinds::class));
    }

    public function test_the_old_ledger_says_unknown_and_not_zero(): void
    {
        $this->tax(1, 'percent', '5');
        $this->entry('2026-05-02', [[70, '0', '5', ['tax_odoo_id' => 1, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أساسية']]], ['move_type' => 'out_invoice']);
        DB::table('odoo_sync_cursors')->where('entity', 'like', 'ledger%')->update(['transform_version' => 2, 'complete_version' => 2]);
        $x = TaxAgainstRate::of($this->books(), $this->may())[$this->key(1)];
        $this->assertSame(['5.000', null, null], [$x['recorded'], $x['expected'], $x['difference']]);
        $this->assertStringContainsString('لم يُعَد استيرادُ', (string) $x['why']);
    }

    public function test_hidden_tax_other_companies_and_companies_without_it_see_nothing(): void
    {
        $this->tax(1, 'percent', '5');
        $this->entry('2026-05-02', [[10, '5', '0'], [70, '0', '5', ['tax_odoo_id' => 1, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أساسية']]], ['move_type' => 'out_invoice']);
        $this->settle('role', 80, 'loan_received');
        $blind = $this->person(['approve' => 1], rules: ['fin' => ['tax' => 'hide']]);
        $this->assertSame(['role'], ChoiceDesk::open($blind));
        $this->actingAs($blind)->get('/company-books/choices?of=tax')->assertOk()->assertDontSee('ضريبة 1');
        $this->actingAs($blind)->post('/company-books/choices', ['company' => $this->co->id, 'of' => 'tax', 'do' => 'ask', 'key' => $this->key(1), 'choice' => 'standard'])->assertNotFound();
        // القرضُ من نوع حساب الضريبة: لا يُفصل لمن حُجبت عنه، فما يبقى يقولها
        $this->assertArrayNotHasKey('from:role:loan_received', $this->cash($blind));
        $this->assertSame('5005.000', $this->cash($blind)['from:liability_current'], 'مجموعان معاً');
        $this->assertArrayHasKey('from:role:loan_received', $this->cash());

        // حسابٌ آخرُ في أودو بالأرقام نفسِها، وشركةٌ أخرى
        [$other, $src] = $this->another();
        $this->booksOn($other, $src, '2026-06-15 06:00:00');
        $this->account(80, '2400', 'حسابُ غيرهم', 'liability_current', $src);
        $this->assertSame('missing', ChoiceDesk::act($this->clerk, $this->co->id, 'role', 'ask', ['key' => $this->key(80, $src), 'choice' => 'loan_received'])['code']);
        $far = $this->reader([$other->id], array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1, 'e' => 1]]));
        $this->assertSame([], ChoiceDesk::open($far), 'لم تُفعَّل لشركته');
        $this->actingAs($far)->get('/company-books/choices?company=' . $this->co->id)->assertOk()->assertDontSee('بنك الخليج');
        CompanyFeatures::set($this->owner, AccountRoles::FEATURE, $other->id, true, 'تجربة');
        $this->actingAs($far->fresh())->get('/company-books/choices?of=role&company=' . $this->co->id)->assertNotFound();
        $this->assertSame([], Confirmed::of(Books::for($far, $other->id), AccountRoles::class));
        CompanyFeatures::set($this->owner, AccountRoles::FEATURE, $this->co->id, false, 'إيقاف');
        $this->assertArrayNotHasKey('from:role:loan_received', $this->cash());
    }

    /** @return array{0: \App\Models\Company, 1: OdooCompany} */
    private function another(): array
    {
        $co = $this->company('باء');

        return [$co, $this->source($co, 'KWD')];
    }

    public function test_the_web_asks_for_identity_to_confirm_and_the_phone_reads_the_same(): void
    {
        $in = ['company' => $this->co->id, 'of' => 'role'];
        $this->actingAs($this->clerk)->post('/company-books/choices', $in + ['do' => 'ask', 'key' => $this->key(80), 'choice' => 'loan_received'])->assertSessionHas('ok');
        $this->actingAs($this->second)->post('/company-books/choices', $in + ['do' => 'confirm', 'id' => $this->waiting()])->assertRedirectContains('stepup');
        $this->assertSame([], Confirmed::of($this->books(), AccountRoles::class));
        $this->actingAs($this->second)->get('/company-books/choices?of=role')->assertOk()->assertSee('اعتمد')->assertSee('بنك الخليج');
        app('auth')->forgetGuards();
        $h = $this->bearer($this->mobileLogin($this->second)['access_token']);
        $r = $this->withHeaders($h)->getJson('/api/mobile/v1/ops/books/choices?of=role')->assertOk()->json('data');
        $this->assertSame([1, true, null], [$r['waiting'], $r['items'][0]['asked']['confirm'], $r['items'][0]['choice']]);
        $this->withHeaders($h + ['Idempotency-Key' => 'k1'])->postJson('/api/mobile/v1/ops/books/choices', $in + ['do' => 'confirm', 'id' => $this->waiting()])->assertStatus(428);
        $this->actingAs($this->second)->identityConfirmed()->post('/company-books/choices', $in + ['do' => 'confirm', 'id' => $this->waiting()])->assertSessionHas('ok');
        $this->assertSame('loan_received', AccountRoles::of($this->books())[$this->key(80)]);
        $this->actingAs($this->clerk)->get('/company-books?company=' . $this->co->id)->assertOk()->assertSee('حسابات المالك والقروض');
    }
}
