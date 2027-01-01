<?php

namespace Tests\Feature\Review35;

use App\Models\EntityTax;
use App\Models\Group\CompanyGroupMember;
use App\Support\Group\Arrangements;
use App\Support\Group\Dealings;
use App\Support\Law\EntityScope;
use App\Support\Law\Tax\TaxDesk;
use App\Support\Law\Tax\TaxPage;
use App\Support\Platform\CompanyFeatures;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Group\ConsolidationFixture;
use Tests\TestCase;

/** ما لا يُعرف لا يخرج صفراً، والدفعةُ لا تُحسب مرّتين */
class UnknownAndTaxTest extends TestCase
{
    use ConsolidationFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks();
        foreach ([$this->head, $this->sub] as $c) foreach ([EntityScope::FEATURE, TaxDesk::FEATURE, Arrangements::FEATURE] as $f) CompanyFeatures::set($this->owner, $f, (string) $c->id, true, 'تجربة');
    }

    private function tax(): EntityTax
    {
        $this->account(8, '2300', 'ضريبةٌ مستحقّة', 'liability_current', $this->by);
        $this->entry('2026-03-31', [[5, '130', '0'], [8, '0', '130']], [], $this->by);
        $t = TaxDesk::open($this->owner, $this->entity['sub'], ['name' => 'ضريبةُ الدخل', 'currency' => 'KWD', 'accounts' => [$this->by->id . ':8']], array_keys(TaxPage::accounts($this->owner, $this->entity['sub'])));
        TaxDesk::record($this->owner, $this->entity['sub'], (string) $t->id, ['kind' => 'due', 'from' => '2026-01-01', 'to' => '2026-03-31', 'on' => '2026-04-30', 'amount' => '130', 'source' => 'إقرار'], [(string) $this->sub->id]);

        return $t;
    }

    /** الاستيرادُ متأخّرٌ عن الشهر: الرصيدُ مجهول، لا صفرٌ وفرقُه 130 */
    public function test_a_tax_balance_in_books_that_did_not_arrive_is_unknown_not_zero(): void
    {
        $this->tax();
        $this->assertSame('130.000', (string) TaxPage::of($this->owner, $this->entity['sub'], '2026-06')['rows'][0]['ledger']['ledger']->toScale(3));
        $this->booksOn($this->sub, $this->by, '2026-05-20 20:59:59');
        $l = TaxPage::of($this->owner, $this->entity['sub'], '2026-06')['rows'][0]['ledger'];
        $this->assertNull($l['ledger'], 'خرج الرصيدُ ' . $l['ledger'] . ' والفرقُ ' . $l['gap']);
    }

    /** والدفترُ لم يُستورد قطّ: تعاملٌ صفرٌ بين شركتين؟ لا، مجهول */
    public function test_dealings_from_books_that_never_arrived_are_unknown_not_zero(): void
    {
        $this->identified($this->owner);
        Arrangements::write($this->owner, ['provider' => (string) $this->head->id, 'receiver' => (string) $this->sub->id, 'kind' => 'services', 'title' => 'إدارة', 'starts' => '2026-01-01', 'price_kind' => 'cost_plus', 'price_basis' => 'وقت']);
        DB::table('odoo_ledger_lines')->where('odoo_company_id', $this->by->id)->delete();
        DB::table('odoo_sync_cursors')->where('connection_id', $this->by->connection_id)->where('entity', 'like', 'ledger@%')->update(['complete_through_utc' => null, 'first_completed_at' => null]);
        $mine = Arrangements::reach($this->owner);
        $row = collect(Dealings::of($this->owner, (string) $this->head->id, $mine, Arrangements::query($mine)->get()->toBase(), '2026-06-01', '2026-06-30')['pairs'])->firstWhere('provider', (string) $this->head->id);
        $this->assertNull($row['expense']['amount'], 'خرج ' . $row['expense']['amount'] . '، وقيل: ' . implode(' | ', array_column($row['says'], 1)));
    }

    /** نقرتان على «اكتب»: الإيصالُ نفسُه دفعتان */
    public function test_the_same_receipt_is_not_counted_twice(): void
    {
        $t = $this->tax();
        $paid = fn () => TaxDesk::record($this->owner, $this->entity['sub'], (string) $t->id, ['kind' => 'paid', 'from' => '2026-01-01', 'to' => '2026-03-31', 'on' => '2026-04-20', 'amount' => '65', 'source' => 'إيصال رقم 771'], [(string) $this->sub->id]);
        $paid();
        try {
            $paid();
        } catch (ValidationException) {
        }
        $this->assertSame('65.000', (string) TaxPage::of($this->owner, $this->entity['sub'], '2026-06')['rows'][0]['periods'][0]['left']->toScale(3), 'قيل سُدِّد والمدفوعُ نصفُه');
    }

    /** خرجت في وسط يونيو. الشاشةُ تقول: أعدّها حتى نهاية شهر خروجها. وهي كذلك، ولا تُعدّ أبداً */
    public function test_the_advice_for_a_company_that_left_mid_month_can_be_followed(): void
    {
        $this->ready($this->owner);
        $this->joined($this->group, $this->stranger, '2026-01-01', '2026-06-15');
        $why = implode('|', self::why($this->built('2026-06-01', '2026-06-30')));
        $this->assertStringNotContainsString('أعدّ القوائمَ حتى نهاية شهر خروجها', $why, 'الفترةُ هي ما نُصح به نفسُه');
    }
}
