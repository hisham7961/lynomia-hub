<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Models\User;
use App\Support\Fabric\Contracts\Reference;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Reconcile\OneSale;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * الطلبُ وأمرُه في أودو ودفعتُه وتحويلُها بيعٌ واحد، ولكلٍّ كلمتُه.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Reconcile/OneSaleIsOneTest.php (بلا فاتورةٍ ولا إعلان)
 */
class OneSaleIsOneTest extends TestCase
{
    use FabricWorld, MoneyOnItsWay, RefreshDatabase, ThingsOfTheWorld;

    private ConnectSource $gate;

    private ConnectSource $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-15 09:00:00');
        $this->openTheFabric();
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
    }

    /** @return ?array<string, mixed> */
    private function sale(ConnectSource $at, string $key, ?User $reader = null): ?array
    {
        return $this->app->make(OneSale::class)->of((string) $at->company_id, Reference::toSource((string) $at->id, 'orders', $key), $reader ?? $this->owner);
    }

    /** @return array<string, string> كلُّ كلمةٍ باختصار: `told 300` */
    private function words(?array $sale): array
    {
        $said = [];
        foreach ($sale['words'] as $one) $said[$one['id']] = trim($one['state'] . ' ' . implode(' و', array_map(static fn (array $amount): string => self::inPlain($amount['amount']) . ($amount['currency'] === 'KWD' ? '' : " {$amount['currency']}"), $one['amounts'])));

        return $said;
    }

    /** المثالُ كلُّه: ثلاثمئةٌ طُلبت وقُيّدت ودُفعت، ورسمُها ستة، فيصل ٢٩٤ */
    public function test_an_order_its_order_in_the_books_and_its_payment_of_300_are_one_sale_of_300(): void
    {
        $books = $this->booksOf($this->ours);
        $this->booked($books, '1001', '300', ['order_day' => '2026-05-11']);
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-10', '300', ['order_number' => '1001', 'fee' => '6']);
        // قبل الربط: لا يُنسب إليه أمرٌ لم يُربط به
        $this->assertSame('none', $this->words($this->sale($this->shop, '1001'))['booked']);
        $this->look($this->ours, 'order');
        $this->assertSame(['ordered' => 'told 300', 'booked' => 'told 300', 'paid' => 'told 300', 'given_back' => 'none', 'paid_out' => 'expected 294'], $this->words($this->sale($this->shop, '1001')));

        $this->paidOut($this->gate, 'po-1', '294', '2026-05-14', [['charge', 'p-1', '300', '6']], ['reference' => 'PAY2026']);
        $this->look($this->ours, 'transfer');
        $this->assertSame('expected 294', $this->words($this->sale($this->shop, '1001'))['paid_out']);
        $this->moves($this->bank, 'm-1', '2026-05-16', '294', ['reference' => 'PAY2026']);
        $this->look($this->ours, 'transfer');
        $sale = $this->sale($this->shop, '1001');
        $this->assertSame('seen 294', $this->words($sale)['paid_out']);
        $this->assertSame(['متجر مخترع', 'أودو · S100', 'بوابة الدفع'], [$sale['words'][0]['by'][0], $sale['words'][1]['by'][0], $sale['words'][2]['by'][0]]);
        $this->assertSame(['ظهر في البنك', '2026-05-10'], [$sale['words'][4]['state_label'], $sale['day']]);

        // ما أُلغي في أودو لم يعد أمراً، والحركةُ التي عُكست لم تصل
        DB::table('odoo_sales_orders')->update(['state' => 'cancel']);
        $this->moves($this->bank, 'm-2', '2026-05-17', '-294', ['reverses_key' => 'm-1']);
        $words = $this->words($this->sale($this->shop, '1001'));
        $this->assertSame(['none', 'expected 294'], [$words['booked'], $words['paid_out']]);
    }

    /** السوقُ والمتجرُ الذي ينقل عنه يذكرانه: يُعدّ مرّة، ودفعتُه مرّة */
    public function test_an_order_two_shops_tell_of_is_one_sale_whichever_of_them_is_asked(): void
    {
        $this->ordered($this->other, '1001', '300', '2026-05-10', ['refs' => ['marketplace' => 'M-9']]);
        $this->ordered($this->shop, 'M-9', '300', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-10', '300', ['order_number' => 'M-9', 'refunded' => '40', 'fee' => '6']);
        $this->look($this->ours, 'order');
        $first = null;
        foreach ([[$this->shop, 'M-9'], [$this->other, '1001']] as [$at, $key]) {
            $sale = $this->sale($at, $key);
            $first ??= $sale['first']['key'];
            $this->assertSame([$first, 1], [$sale['first']['key'], count($sale['others'])]);
            $this->assertSame(['told 300', 'told 300', 'told 40', 'expected 254'], array_values(array_diff_key($this->words($sale), ['booked' => 1])));
        }
        // ما كان يُعدّ أُلغي، والبيعُ قائمٌ حيث لم يُلغَ
        [$at, $other] = $first === '1001' ? [$this->other, 'M-9'] : [$this->shop, '1001'];
        $this->ordered($at, $first, '300', '2026-05-10', $first === '1001' ? ['refs' => ['marketplace' => 'M-9'], 'state' => 'cancelled'] : ['state' => 'cancelled'], '2026-05-11T08:00:00Z');
        $this->assertSame($other, $this->sale($at, $first)['first']['key']);
    }

    /** ما رُدّ يُخصم ممّا يصل: في التحويل نفسِه، أو لا يزال على التحويل القادم */
    public function test_what_was_given_back_goes_off_what_comes_and_an_unknown_fee_makes_it_unknown(): void
    {
        $this->ordered($this->shop, '1001', '100', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-10', '100', ['order_number' => '1001', 'fee' => '2']);
        $this->takeIn($this->gate, 'refunds', new Row('r-1', CarbonImmutable::parse('2026-05-12T08:00:00Z'), ['charge_key' => 'p-1', 'amount' => '30', 'currency' => 'KWD', 'state' => 'done', 'made_at' => '2026-05-12T08:00:00Z']));
        $this->assertSame(['told 100', 'told 30', 'expected 68'], array_slice(array_values($this->words($this->sale($this->shop, '1001'))), 2));
        $this->paidOut($this->gate, 'po-1', '68', '2026-05-14', [['charge', 'p-1', '100', '2'], ['refund', 'r-1', '-30']], ['reference' => 'PAY2026']);
        $this->moves($this->bank, 'm-1', '2026-05-16', '67.500', ['reference' => 'PAY2026', 'fee' => '0.500']);
        $this->look($this->ours, 'transfer');
        // نقص نصفٌ أخذه البنك: وصل كلُّه
        $this->assertSame('seen 68', $this->words($this->sale($this->shop, '1001'))['paid_out']);

        $this->ordered($this->shop, '1002', '50', '2026-05-10');
        $this->charged($this->gate, 'p-2', '2026-05-10', '50', ['order_number' => '1002']);
        $this->assertSame(['told 50', 'none', 'unknown'], array_slice(array_values($this->words($this->sale($this->shop, '1002'))), 2));
    }

    /** بعضُ التحويل ليس التحويل، وما قبله شخصٌ كما هو وصل */
    public function test_a_part_of_a_payout_at_the_bank_is_not_all_of_it_until_a_person_lets_it_stand(): void
    {
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-10', '300', ['order_number' => '1001', 'fee' => '6', 'payout_key' => 'po-1']);
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-14', [], ['reference' => 'PAY2026', 'expected_on' => '2026-05-16']);
        $this->moves($this->bank, 'm-1', '2026-05-16', '290', ['reference' => 'PAY2026']);
        $this->allWasRead();
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame('expected 294', $this->words($this->sale($this->shop, '1001'))['paid_out']);
        $case = $this->caseOf('payout_bank', 'po-1');
        $this->actingAs($this->owner);
        $this->app->make(\App\Support\Fabric\Reconcile\ByHand::class)->accept($this->owner, (string) $this->ours->id, $case->id, 'رسمٌ متّفقٌ عليه', \App\Support\Fabric\Reconcile\ByHand::seen($case));
        $this->assertSame('seen 294', $this->words($this->sale($this->shop, '1001'))['paid_out']);
    }

    public function test_every_word_is_for_who_may_read_it_and_another_company_has_no_such_sale(): void
    {
        $this->booked($this->booksOf($this->ours), '1001', '300', ['order_day' => '2026-05-11']);
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-10', '300', ['order_number' => '1001', 'fee' => '6']);
        $this->look($this->ours, 'order');
        $sells = $this->words($this->sale($this->shop, '1001', $this->reader(['fin'], [$this->ours])));
        $this->assertSame(['told 300', 'told 300', 'hidden', 'hidden', 'hidden'], array_values($sells));
        \App\Support\Platform\CompanyFeatures::set($this->owner, \App\Support\Sources\MirrorScope::FEATURE, (string) $this->ours->id, false, 'أُوقفت');
        $this->assertSame('hidden', $this->words($this->sale($this->shop, '1001'))['booked']);

        $this->assertNull($this->sale($this->shop, '1001', $this->reader(['fin'], [$this->theirs])));
        $this->assertNull($this->sale($this->shop, '1001', $this->reader(['tasks'])));
        $this->assertNull($this->sale($this->shop, 'nothing'));
        $this->assertNull($this->app->make(OneSale::class)->of((string) $this->theirs->id, Reference::toSource((string) $this->shop->id, 'orders', '1001'), $this->owner), 'مصدرٌ لنا في شركةِ غيرنا');
        $this->ordered($this->shop, 't-1', '300', '2026-05-10', ['is_test' => true]);
        $this->assertNull($this->sale($this->shop, 't-1'));
        \App\Support\Platform\CompanyFeatures::set($this->owner, \App\Support\Fabric\FactScope::FEATURE, (string) $this->ours->id, false, 'أُوقفت');
        $this->assertNull($this->sale($this->shop, '1001'));
    }
}
