<?php

namespace Tests\Feature\Review43;

use App\Models\User;
use App\Support\Insights\Books\Choices\ChoiceDesk;
use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Choices\AccountRoles;
use App\Support\Metrics\Books\Choices\Confirmed;
use App\Support\Metrics\Books\LedgerEvidence;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Platform\CompanyFeatures;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;

/** مراجعة ٤٣، E-056 وB-020 */
class ChoicesAttackTest extends BooksCase
{
    private User $clerk;

    private User $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->story();
        foreach ([[70, '2300', 'ضريبة', 'liability_current'], [80, '2400', 'بنك الخليج', 'liability_current'], [81, '1400', 'سلفة', 'asset_current'], [82, '3100', 'مسحوبات', 'equity']] as [$id, $code, $n, $k]) $this->account($id, $code, $n, $k);
        $this->entry('2026-05-06', [[10, '5000', '0'], [80, '0', '5000']]);
        $this->entry('2026-05-07', [[81, '120', '0'], [10, '0', '120']]);
        // قيدٌ واحد: قسطُ قرضٍ 400 ومسحوباتٌ 75 وإيجارٌ 25 من البنك
        $this->entry('2026-05-08', [[80, '400', '0'], [82, '75', '0'], [60, '25', '0'], [10, '0', '500']]);
        CompanyFeatures::set($this->owner, AccountRoles::FEATURE, $this->co->id, true, 'تجربة');
        $this->clerk = $this->person();
        $this->second = $this->person(['approve' => 1]);
    }

    private function person(array $flags = [], array $rules = []): User
    {
        return $this->reader([$this->co->id], array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1, 'e' => 1]]), ['flags' => $flags, 'field_rules' => $rules]);
    }

    private function ask(int $id, string $role): string
    {
        $r = ChoiceDesk::act($this->clerk, $this->co->id, 'role', 'ask', ['key' => $this->src->id . ':' . $id, 'choice' => $role]);
        $this->assertSame('asked', $r['code'], (string) $r['why']);

        return (string) DB::table(Confirmed::TABLE)->where('state', 'asked')->where('subject_odoo_id', $id)->value('id');
    }

    private function confirm(string $id, ?User $u = null): array
    {
        return ChoiceDesk::act($u ?? $this->second, $this->co->id, 'role', 'confirm', ['id' => $id]);
    }

    private function cash(User $u): array
    {
        return Statements::cashFlow(Books::for($u, $this->co->id), DateRange::of('2026-05-01', '2026-05-31'));
    }

    /**
     * باليد، مايو: 300 من العملاء، −150 إيجار، +5000 قرض، −120 سلفة، −500 (400 قسط، 75 مسحوبات، 25 إيجار) = 4530.
     * التمويل 4600 − 75 = 4525، والاستثمار −120، والتشغيل 300 − 175 = 125
     */
    public function test_three_roles_by_hand_and_every_section_adds_up(): void
    {
        $was = $this->cash($this->clerk)['figures'];
        foreach ([80 => 'loan_received', 81 => 'loan_given', 82 => 'owner_drawings'] as $id => $role) $this->assertSame('confirmed', $this->confirm($this->ask($id, $role))['code']);
        $c = $this->cash($this->clerk);
        $this->assertSame(['4530.000', '125.000', '-120.000', '4525.000'], [$c['figures']['net'], $c['figures']['operating'], $c['figures']['investing'], $c['figures']['financing']]);
        $this->assertSame([$was['opening'], $was['net'], $was['closing']], [$c['figures']['opening'], $c['figures']['net'], $c['figures']['closing']]);
        $sum = BigDecimal::zero();
        foreach ($c['lines'] as $l) if (str_starts_with($l['key'], 'from:')) {
            $sum = $sum->plus($l['amounts']['amount']);
            $this->assertTrue(BigDecimal::of((string) LedgerEvidence::page(Books::for($this->clerk, $this->co->id), $l['open'])['total'])->negated()->isEqualTo($l['amounts']['amount']), $l['key']);
        }
        $this->assertSame('4530.000', (string) $sum);
    }

    /** زميلٌ يرسل رابطَ «قرضٌ علينا» لمن حُجبت عنه الضريبة، أو يُفتح بعد إيقاف القدرة: لا يُقال له صفر */
    public function test_the_link_of_a_role_line_never_says_zero_when_it_cannot_answer(): void
    {
        $this->entry('2026-05-02', [[10, '5', '0'], [70, '0', '5', ['tax_odoo_id' => 1, 'tax_name' => 'ض', 'tax_group_odoo_id' => 7, 'tax_group_name' => 'أساسية']]], ['move_type' => 'out_invoice']);
        $this->confirm($this->ask(80, 'loan_received'));
        $open = collect($this->cash($this->clerk)['lines'])->firstWhere('key', 'from:role:loan_received')['open'];
        $of = fn (User $u) => LedgerEvidence::page(Books::for($u, $this->co->id), $open);
        $this->assertSame('-4600.000', $of($this->clerk)['total']);
        $blind = $of($this->person(rules: ['fin' => ['tax' => 'hide']]));
        CompanyFeatures::set($this->owner, AccountRoles::FEATURE, $this->co->id, false, 'إيقاف');
        $off = $of($this->clerk);
        $this->assertSame([false, false], [$blind['state'] === 'ok' && $blind['total'] === '0.000', $off['state'] === 'ok' && $off['total'] === '0.000'], 'محجوبٌ عنه، ثم بعد الإيقاف: «0.000» وحالُه ok');
    }

    public function test_a_right_withdrawn_before_the_confirmation_and_a_person_of_another_company(): void
    {
        $id = $this->ask(80, 'loan_received');
        $this->second->role->update(['matrix' => array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1]])]);
        $this->assertSame('forbidden', $this->confirm($id, $this->second->fresh())['code']);
        $other = $this->company('باء');
        $far = $this->reader([$other->id], array_replace($this->booksMatrix(cash: true), ['entries' => ['v' => 1, 'e' => 1]]), ['flags' => ['approve' => 1]]);
        $this->assertSame('missing', $this->confirm($id, $far)['code']);
        $this->assertSame([], Confirmed::of(Books::for($this->clerk, $this->co->id), AccountRoles::class));
    }

    /** اقترحه «بنك الخليج»، ثم صار الرقمُ نفسُه في أودو «أمانات الموظفين» بالنوع نفسِه: ليس ما اقتُرح */
    public function test_what_is_confirmed_is_what_was_proposed(): void
    {
        $id = $this->ask(80, 'loan_received');
        DB::table('odoo_accounts')->where('odoo_id', 80)->update(['name' => 'أمانات الموظفين', 'code' => '2477']);
        $this->assertSame('moved', $this->confirm($id)['code']);
    }
}
