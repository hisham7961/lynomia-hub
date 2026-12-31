<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Reconcile\CaseDesk;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * ما لا يتّفق كما يُقرأ: لمن، وبأيِّ ترتيب، وماذا يُقال في كلِّ حالة.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Reconcile/TheCasesAreReadTest.php (على الخدمة)
 */
class TheCasesAreReadTest extends TestCase
{
    use FabricWorld, MoneyOnItsWay, RefreshDatabase, ThingsOfTheWorld;

    private ConnectSource $gate;

    private ConnectSource $bank;

    private CaseDesk $desk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-25 09:00:00');
        $this->openTheFabric();
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
        $this->moves($this->bank, 'first', '2026-01-02', '1');
        $this->allWasRead();
        $this->desk = $this->app->make(CaseDesk::class);
    }

    private function threeCases(): void
    {
        foreach (['po-1' => ['294', 'KWD'], 'po-2' => ['500', 'SAR'], 'po-3' => ['12', 'KWD']] as $key => [$amount, $currency]) {
            $this->pays($this->gate, $key, '2026-05-14', $amount, ['expected_on' => '2026-05-18', 'currency' => $currency]);
        }
        $this->reconciled('2026-05-14', '2026-05-14');
    }

    public function test_the_largest_difference_comes_first_and_two_currencies_are_never_one(): void
    {
        $this->threeCases();
        $told = $this->desk->list($this->owner, (string) $this->ours->id);
        $this->assertSame([3, ['po-1', 'po-3', 'po-2']], [$told['all'], array_column($told['rows'], 'key')]);
        $row = $told['rows'][0];
        $this->assertSame(['تحويل PO-po-1', 'بوابة الدفع', '294.000000', null, 'الطرفان غير متطابقين', ['ما حُوّل', 'ما قيّده البنك'], true, false], [$row['title'], $row['source'], $row['expected'], $row['observed_text'], $row['reason_label'], $row['sides'], $row['may_accept'], $row['may_reopen']]);
        $this->assertSame(['waiting' => 3, 'unsure' => 0, 'explained' => 0], array_diff_key(CaseDesk::counts($this->owner, (string) $this->ours->id), ['by' => 1]));
        $this->assertSame(3, CaseDesk::counts($this->owner, (string) $this->ours->id)['by']['payout_bank']);
        $this->assertSame([1, 2, ['po-2']], [$this->desk->list($this->owner, (string) $this->ours->id, size: 2)['page'], $this->desk->list($this->owner, (string) $this->ours->id, size: 2)['pages'], array_column($this->desk->list($this->owner, (string) $this->ours->id, page: 9, size: 2)['rows'], 'key')]);
        foreach ([['payout_parts', 'waiting', 0], ['payout_bank', 'waiting', 3], ['payout_bank', 'unsure', 0], [null, 'explained', 0], [null, 'closed', 0], [null, 'other', 0], ['other', 'waiting', 0]] as [$kind, $show, $many]) {
            $this->assertSame($many, $this->desk->list($this->owner, (string) $this->ours->id, $kind, $show)['all'], "{$kind} {$show}");
        }
        // ما أُغلق يُقرأ بعده
        $this->moves($this->bank, 'm-3', '2026-05-18', '12', ['reference' => 'PO-po-3']);
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['po-3'], array_column($this->desk->list($this->owner, (string) $this->ours->id, null, 'closed')['rows'], 'key'));
    }

    public function test_one_case_says_both_sides_and_what_would_close_it_and_never_the_words_of_the_bank_to_who_may_not_read_them(): void
    {
        $this->pays($this->gate, 'po-1', '2026-05-14', '294', ['expected_on' => '2026-05-18', 'reference' => 'PAY2026']);
        $this->moves($this->bank, 'm-1', '2026-05-18', '290', ['reference' => 'PAY2026', 'about' => 'تحويل من نور المخترعة']);
        $this->reconciled('2026-05-14', '2026-05-14');
        $case = $this->caseOf('payout_bank', 'po-1');
        $told = $this->desk->one($this->owner, (string) $this->ours->id, $case->id);
        $this->assertSame(['تحويل PAY2026', 'حركة PAY2026'], array_column($told['parts'], 'name'));
        $this->assertSame(['تُغلق من تلقاء نفسها حين يقيّد البنك مبلغ التحويل.', 'مدفوع', [['key' => 'movements', 'label' => 'حركات مقيّدة', 'value' => 1]], '4.000000'], [$told['closes'], $told['said'], $told['counts'], $told['difference']]);
        $this->assertSame([['فُتحت', null]], array_map(static fn (array $one): array => [$one['label'], $one['by']], $told['steps']));
        $this->assertStringContainsString('نور المخترعة', (string) json_encode($told, JSON_UNESCAPED_UNICODE));
        $noWords = $this->reader(['fin', 'banks'], role: ['field_rules' => ['banks' => ['iban' => 'hide']]]);
        $its = $this->desk->one($noWords, (string) $this->ours->id, $case->id);
        $this->assertStringNotContainsString('نور', (string) json_encode($its, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('لا يظهر لدورك', (string) json_encode($its, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($its['may_accept']);
    }

    public function test_the_payments_of_an_order_are_told_and_which_of_them_are_not_added(): void
    {
        $this->ordered($this->shop, '1001', '300', '2026-05-10', ['number' => '#1001']);
        $this->charged($this->gate, 'p-1', '2026-05-10', '290', ['order_number' => '1001']);
        $this->charged($this->shop, 'tx-1', '2026-05-10', '290', ['order_key' => '1001']);
        $this->reconciled('2026-05-10', '2026-05-10');
        $case = $this->caseOf('order_payment', '1001');
        $told = $this->desk->one($this->owner, (string) $this->ours->id, $case->id);
        $this->assertSame(['طلب #1001', ['طلب #1001', 'دفعة p-1', 'دفعة tx-1'], [null, 'الدفعة نفسها كما يذكرها مصدر آخر: لا تُجمع معها']], [$told['title'], array_column($told['parts'], 'name'), array_column($told['parts'], 'note')]);
        $this->assertSame([['payments', 1], ['behind', 1]], array_map(static fn (array $one): array => [$one['key'], $one['value']], $told['counts']));
    }

    public function test_the_way_of_a_payout_and_the_orders_of_a_day_that_wait(): void
    {
        $this->charged($this->gate, 'p-1', '2026-05-10', '300', ['fee' => '10']);
        $this->paidOut($this->gate, 'po-1', '280', '2026-05-14', [['charge', 'p-1', '300', '10'], ['reserve', 'held', '-5']]);
        $this->reconciled('2026-05-14', '2026-05-14');
        $told = $this->desk->one($this->owner, (string) $this->ours->id, $this->caseOf('payout_parts', 'po-1')->id);
        $this->assertSame([['الرسوم', '-10.000000'], ['المحتجز', '-5.000000']], array_map(static fn (array $one): array => [$one['label'], self::amount($one['amount'])], $told['way']));
        $this->assertStringContainsString('300', (string) $told['gross']);

        $books = $this->booksOf($this->ours);
        $this->booksWereRead($books, '2026-05-25 05:00:00');
        foreach (range(1, 6) as $at) {
            $this->ordered($this->shop, "20{$at}", '10', "2026-05-0{$at}");
            $this->booked($books, "20{$at}", '10', ['order_day' => "2026-05-0{$at}"]);
        }
        foreach (['301' => '20', '302' => '30'] as $key => $total) $this->ordered($this->shop, (string) $key, $total, '2026-05-12');
        $this->reconciled('2026-05-01', '2026-05-12');
        $told = $this->desk->one($this->owner, (string) $this->ours->id, $this->caseOf('order_books', 'day:2026-05-12')->id);
        $this->assertSame(['طلبات يوم 2026-05-12', true, 2, 2, ['301', '302'], []], [$told['title'], $told['is_of_a_day'], $told['counted'], $told['waiting_all'], array_column($told['waiting'], 'number'), $told['parts']]);
    }

    /** لكلِّ نوعٍ من يرى طرفيه: ومن لا يراهما لا يعرف كم حالةً هناك */
    public function test_a_kind_is_for_who_sees_both_of_its_sides(): void
    {
        $books = $this->booksOf($this->ours);
        $this->booked($books, '1001', '300', ['order_day' => '2026-05-10', 'state' => 'cancel']);
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->threeCases();
        $this->reconciled('2026-05-10', '2026-05-14');
        $company = (string) $this->ours->id;
        $case = $this->caseOf('payout_bank', 'po-1');
        $books = $this->caseOf('order_books', '1001');
        $all = ['order_books', 'order_payment', 'payout_parts', 'payout_bank'];
        $this->assertSame([$all, 4], [CaseDesk::kinds($this->owner, $company), $this->desk->list($this->owner, $company)['all']]);

        $sells = $this->reader(['fin'], [$this->ours]);
        $this->assertSame([['order_books'], 1, ['waiting' => 1, 'by' => ['order_books' => 1]]], [CaseDesk::kinds($sells, $company), $this->desk->list($sells, $company)['all'], array_intersect_key(CaseDesk::counts($sells, $company), ['waiting' => 1, 'by' => 1])]);
        $this->assertNotNull($this->desk->one($sells, $company, $books->id));
        $this->assertNull($this->desk->one($sells, $company, $case->id));
        // وكذلك ما يُذكر من حالاتٍ في صفحة السجلّ
        $beside = fn (\App\Models\User $u, string $about, string $source, string $key): array => array_column($this->desk->about($u, $company, $about, $source, $key), 'kind');
        $this->assertSame([['payout_bank'], [], ['order_books']], [$beside($this->owner, 'payouts', (string) $this->gate->id, 'po-1'), $beside($sells, 'payouts', (string) $this->gate->id, 'po-1'), $beside($sells, 'orders', (string) $this->shop->id, '1001')]);

        foreach ([$this->reader(['tasks']), $this->reader(['fin', 'banks'], [$this->theirs]), $this->reader(['fin', 'banks'], role: ['field_rules' => ['fin' => ['total' => 'hide']]])] as $nobody) {
            $this->assertSame([[], 0, 0], [CaseDesk::kinds($nobody, $company), $this->desk->list($nobody, $company)['all'], CaseDesk::counts($nobody, $company)['waiting']]);
            $this->assertNull($this->desk->one($nobody, $company, $case->id));
        }
        // رقمُ حالةٍ لنا في عنوان شركةٍ أخرى
        $this->assertNull($this->desk->one($this->owner, (string) $this->theirs->id, $case->id));
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $company, false, 'أُوقفت');
        $this->assertSame(array_slice($all, 1), CaseDesk::kinds($this->owner, $company));
        CompanyFeatures::set($this->owner, FactScope::FEATURE, $company, false, 'أُوقفت');
        $this->assertSame([[], 0], [CaseDesk::kinds($this->owner, $company), $this->desk->list($this->owner, $company)['all']]);
        $this->assertSame(4, DB::table('reconciliation_cases')->where('company_id', $company)->count());
    }

    /** قائمةٌ من عشرين حالةً لا تسأل القاعدةَ عن كلٍّ منها */
    public function test_a_longer_list_asks_no_more(): void
    {
        $many = function (int $upTo): int {
            for ($at = 1; $at <= $upTo; $at++) $this->pays($this->gate, "po-{$at}", '2026-05-14', (string) (100 + $at), ['expected_on' => '2026-05-18']);
            $this->reconciled('2026-05-14', '2026-05-14');
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->assertCount($upTo, $this->desk->list($this->owner, (string) $this->ours->id)['rows']);
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $few = $many(2);
        $this->assertLessThanOrEqual($few, $many(15));
    }
}
