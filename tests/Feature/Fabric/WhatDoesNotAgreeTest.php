<?php

namespace Tests\Feature\Fabric;

use App\Models\Connect\ConnectSource;
use App\Support\Fabric\Authority\Authorities;
use App\Support\Fabric\Authority\Facts;
use App\Support\Platform\CompanyFeatures;
use App\Support\Fabric\FactScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\Concerns\MoneyOnItsWay;
use Tests\Concerns\ThingsOfTheWorld;
use Tests\TestCase;

/**
 * ما كان يُنتظر بجانب ما رُئي: تأخّر، أو لا يتّفق، أو لا يُحكم عليه بعد. وحالةٌ واحدةٌ لشيءٍ واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Reconcile/WhatDoesNotAgreeTest.php
 */
class WhatDoesNotAgreeTest extends TestCase
{
    use FabricWorld;
    use MoneyOnItsWay;
    use ThingsOfTheWorld;

    private ConnectSource $gate;

    private ConnectSource $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-05-15 09:00:00');
        $this->openTheFabric();
        $this->gate = $this->sourceOf($this->ours, 'gate', ['kind' => 'payment_account', 'name' => 'بوابة الدفع']);
        $this->bank = $this->sourceOf($this->ours, 'bank', ['kind' => 'bank_account', 'name' => 'البنك']);
        // بلا حركةٍ واحدةٍ لا يُعرف أن للشركة بنكاً يُقرأ
        $this->moves($this->bank, 'first', '2026-01-02', '1');
        $this->allWasRead();
    }

    /** ثلاثمئةٌ طُلبت وقُبضت، وستةٌ رسمها، و٢٩٤ حُوّلت ليوم ١٨ */
    private function oneSale(): void
    {
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-10', '300', ['order_number' => '1001', 'fee' => '6']);
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-14', [['charge', 'p-1', '300', '6']], ['reference' => 'PAY2026', 'expected_on' => '2026-05-18']);
    }

    public function test_money_paid_out_is_expected_until_the_bank_shows_it_and_the_case_says_when_it_closed(): void
    {
        $this->oneSale();
        $this->reconciled('2026-05-10', '2026-05-15');
        // الطلبُ ودفعتُه يتّفقان، والتحويلُ وما فيه يتّفقان: لا يُقال عنهما شيء
        $this->assertSame(['payout_bank po-1 | 294 - none | explained: timing'], $this->cases());
        $this->assertSame('2026-05-18', substr((string) $this->caseOf('payout_bank', 'po-1')->due_on, 0, 10));

        // مضى اليومُ الذي قيل، وقُرئ البنكُ بعده
        $this->travelTo('2026-05-20 09:00:00');
        $this->allWasRead();
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['payout_bank po-1 | 294 - none | open: discrepancy'], $this->cases());
        $case = $this->caseOf('payout_bank', 'po-1');

        // المعلَّقةُ ليست مالاً وصل
        $this->moves($this->bank, 'm-1', '2026-05-20', '294', ['reference' => 'PAY2026', 'state' => 'pending']);
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['payout_bank po-1 | 294 - none | open: discrepancy'], $this->cases());
        $this->assertSame(1, $this->caseOf('payout_bank', 'po-1')->evidence['pending']);

        $this->moves($this->bank, 'm-1', '2026-05-20', '294', ['reference' => 'PAY2026'], '2026-05-20T15:00:00Z');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['payout_bank po-1 | 294 - 294 | settled: agreed'], $this->cases());
        $this->assertNotNull($this->caseOf('payout_bank', 'po-1')->closed_at);

        // عكسها البنكُ بأخرى: الحالةُ نفسُها تُفتح من جديد
        $this->travelTo('2026-05-22 09:00:00');
        $this->moves($this->bank, 'm-2', '2026-05-21', '-294', ['reference' => 'BACK', 'reverses_key' => 'm-1']);
        $this->allWasRead();
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['payout_bank po-1 | 294 - none | reopened: discrepancy'], $this->cases());
        $this->assertSame([$case->id, 1, null], [$this->caseOf('payout_bank', 'po-1')->id, $this->caseOf('payout_bank', 'po-1')->evidence['reversed'], $this->caseOf('payout_bank', 'po-1')->closed_at]);
        $this->assertSame(['explained', 'opened', 'settled', 'reopened'], $this->steps($case));

        // ومرّةً أخرى لا يُقال شيءٌ جديد
        $done = $this->reconciled('2026-05-01', '2026-05-22');
        $this->assertSame([4, 0, 0, 0], [DB::table('reconciliation_steps')->count(), $done->opened, $done->moved, $done->settled]);
    }

    public function test_what_was_not_read_that_far_or_is_not_connected_is_not_called_wrong(): void
    {
        $this->oneSale();
        $this->travelTo('2026-05-25 09:00:00');
        $this->allWasRead('2026-05-15T09:00:00Z', 'movements');
        $this->reconciled('2026-05-01', '2026-05-25');
        $this->assertSame(['payout_bank po-1 | 294 - none | open: not_enough_evidence'], $this->cases());
        $this->assertSame(['not_read_that_far'], $this->caseOf('payout_bank', 'po-1')->evidence['limits']);

        $this->allWasRead();
        DB::table('connect_sources')->where('id', $this->bank->id)->update(['kind' => 'table']);
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['no_bank_is_connected'], $this->caseOf('payout_bank', 'po-1')->evidence['limits']);

        // انتهى المصدرُ كلُّه: لا طرفَ ثانياً، فلا يُنظر ولا تُمسّ الحالة
        DB::table('connect_sources')->where('id', $this->bank->id)->update(['state' => ConnectSource::ENDED, 'live_key' => null]);
        $done = $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame([0, 0, 0], [$done->moved, $done->settled, $done->opened]);
        $this->assertSame(['payout_bank po-1 | 294 - none | open: not_enough_evidence'], $this->cases());
    }

    /** لا أحدَ يقول إلى أين قُرئ (ما دخل بملفّ): يكفي أنّ له شيئاً بعد يوم الاستحقاق */
    public function test_where_nobody_says_how_far_a_later_movement_is_what_tells(): void
    {
        $this->oneSale();
        $this->app->instance(\App\Support\Fabric\Contracts\TellsHowFarASourceGoes::class, new \App\Support\Fabric\Lineage\NobodySaysHowFar);
        $this->travelTo('2026-05-25 09:00:00');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['not_read_that_far'], $this->caseOf('payout_bank', 'po-1')->evidence['limits']);
        $this->moves($this->bank, 'later', '2026-05-19', '5');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame(['payout_bank po-1 | 294 - none | open: discrepancy'], $this->cases());
    }

    public function test_how_long_a_payer_usually_takes_is_counted_and_never_guessed(): void
    {
        $parcels = $this->sourceOf($this->ours, 'carrier', ['kind' => 'carrier', 'name' => 'شركة الشحن']);
        // خمسةُ تحويلاتٍ وصلت بعد يومين ويومين وثلاثةٍ وثلاثةٍ وأربعة: تسعةٌ من عشرةٍ في الرابع
        foreach ([2, 2, 3, 3, 4] as $at => $days) {
            $day = CarbonImmutable::parse('2026-04-03')->addDays(4 * $at);
            $this->paidOut($this->gate, "po-{$at}", '50', $day->toDateString(), [], ['reference' => "BATCH{$at}X77"]);
            $this->moves($this->bank, "m-{$at}", $day->addDays($days)->toDateString(), '50', ['reference' => "BATCH{$at}X77"]);
        }
        $this->paidOut($this->gate, 'po-a', '70', '2026-05-12', [], ['reference' => 'LATER1X77']);
        $this->paidOut($this->gate, 'po-b', '80', '2026-05-10', [], ['reference' => 'LATER2X77']);
        $this->paidOut($parcels, 'po-c', '90', '2026-05-10', [], ['reference' => 'LATER3X77']);
        $this->reconciled('2026-04-01', '2026-05-15');

        $this->assertSame([
            'payout_bank po-a | 70 - none | explained: timing', 'payout_bank po-b | 80 - none | open: discrepancy', 'payout_bank po-c | 90 - none | open: not_enough_evidence',
        ], $this->cases('payout_bank'));
        $this->assertSame(['2026-05-16', 4], [substr((string) $this->caseOf('payout_bank', 'po-a')->due_on, 0, 10), $this->caseOf('payout_bank', 'po-a')->evidence['usual_days']]);
        $this->assertSame(['usual_days_unknown'], $this->caseOf('payout_bank', 'po-c')->evidence['limits']);
    }

    /** رسمُ البنك يُعرف من حركته، والمحتجزُ من حالة التحويل، وجزءٌ وصل يبقى مفتوحاً */
    public function test_what_the_bank_kept_is_explained_and_a_part_is_not_the_whole(): void
    {
        $this->paidOut($this->gate, 'po-1', '294', '2026-05-10', [], ['reference' => 'PAY2026A', 'expected_on' => '2026-05-12']);
        $this->moves($this->bank, 'm-1', '2026-05-12', '293.500', ['reference' => 'PAY2026A', 'fee' => '0.500']);
        $this->paidOut($this->gate, 'po-2', '100', '2026-05-10', [], ['reference' => 'PAY2026B', 'state' => 'held']);
        $this->paidOut($this->gate, 'po-3', '200', '2026-05-10', [], ['reference' => 'PAY2026C', 'expected_on' => '2026-05-12']);
        $this->moves($this->bank, 'm-3', '2026-05-12', '150', ['reference' => 'PAY2026C']);
        $this->reconciled('2026-05-10', '2026-05-12');
        $this->assertSame(['payout_bank po-1 | 294 - 293.5 | explained: fee', 'payout_bank po-2 | 100 - none | explained: reserve', 'payout_bank po-3 | 200 - 150 | open: discrepancy'], $this->cases('payout_bank'));
        $this->assertSame('0.500000', self::amount($this->caseOf('payout_bank', 'po-1')->parts[0]['amount']));
    }

    /** حركةٌ من مزوّد دفعٍ لا يُعرف لها تحويل، ثم عُرف */
    public function test_money_from_a_payer_with_no_payout_is_a_case_until_the_payout_is_known(): void
    {
        $this->paidOut($this->gate, 'po-0', '1', '2026-05-01');
        $this->moves($this->bank, 'm-1', '2026-05-12', '77', ['reference' => 'PAY2026Z', 'kind' => 'payout']);
        $this->reconciled('2026-05-10', '2026-05-15');
        $this->assertSame(['payout_bank m-1 | - - 77 | open: not_enough_evidence'], $this->cases('payout_bank'));
        $this->assertSame(['no_payout_is_known'], $this->caseOf('payout_bank', 'm-1')->evidence['limits']);
        $this->paidOut($this->gate, 'po-1', '77', '2026-05-11', [], ['reference' => 'PAY2026Z']);
        $this->reconciled('2026-05-10', '2026-05-15');
        $this->assertSame(['payout_bank m-1 | - - none | settled: agreed'], $this->cases('payout_bank'));
    }

    public function test_a_payout_is_followed_from_its_payments_over_fees_refunds_a_dispute_and_what_is_held(): void
    {
        // ٣٠٠ و٢٠٠ قُبضت، و٥٠ رُدّت، واعتراضٌ بـ١٠٠ خُسر وعليه ٥، و١٦ رسوم، و٤٠ محتجزة: ٢٨٩
        foreach (['p-1' => ['300', '10'], 'p-2' => ['200', '6']] as $key => [$amount, $fee]) $this->charged($this->gate, $key, '2026-05-10', $amount, ['fee' => $fee]);
        $this->takeIn($this->gate, 'refunds', new \App\Support\Fabric\Contracts\Row('r-1', CarbonImmutable::parse('2026-05-11T08:00:00Z'), ['charge_key' => 'p-1', 'amount' => '50', 'currency' => 'KWD', 'state' => 'done', 'made_at' => '2026-05-11T08:00:00Z']));
        $this->takeIn($this->gate, 'disputes', new \App\Support\Fabric\Contracts\Row('d-1', CarbonImmutable::parse('2026-05-11T08:00:00Z'), ['charge_key' => 'p-2', 'amount' => '100', 'currency' => 'KWD', 'state' => 'lost', 'opened_at' => '2026-05-11T08:00:00Z']));
        $items = [['charge', 'p-1', '300', '10'], ['charge', 'p-2', '200', '6'], ['refund', 'r-1', '-50'], ['dispute', 'd-1', '-100', '5'], ['reserve', 'held', '-40']];
        $this->paidOut($this->gate, 'po-1', '289', '2026-05-14', $items, ['expected_on' => '2026-05-18']);
        $this->reconciled('2026-05-01', '2026-05-15');
        $this->assertSame([], $this->cases('payout_parts'));

        $this->paidOut($this->gate, 'po-1', '286', '2026-05-14', $items, [], '2026-05-15T08:00:00Z');
        // دفعةٌ في التحويل لم يذكرها أحدٌ هنا، وما بقي لا يساوي: لا يُحكم
        $this->paidOut($this->gate, 'po-2', '90', '2026-05-14', [['charge', 'p-unknown', '100', '2']]);
        // وتحويلٌ لم يذكر ما فيه، والدفعاتُ تسمّيه
        $this->charged($this->gate, 'p-3', '2026-05-12', '20', ['payout_key' => 'po-3']);
        $this->paidOut($this->gate, 'po-3', '19', '2026-05-14');
        $this->charged($this->gate, 'p-4', '2026-05-12', '20', ['payout_key' => 'po-4', 'fee' => '1']);
        $this->paidOut($this->gate, 'po-4', '19', '2026-05-14');
        // ولا مكوّناتِ ولا دفعات: لا يُقارَن بشيء
        $this->paidOut($this->gate, 'po-5', '500', '2026-05-14');
        $this->reconciled('2026-05-14', '2026-05-14');
        $this->assertSame([
            'payout_parts po-1 | 289 - 286 | open: discrepancy', 'payout_parts po-2 | 98 - 90 | open: not_enough_evidence', 'payout_parts po-3 | 20 - 19 | open: not_enough_evidence',
        ], $this->cases('payout_parts'));
        $case = $this->caseOf('payout_parts', 'po-1');
        $way = array_column($case->evidence['way'], 'amount', 'code');
        $this->assertSame(['-21', '-150', '-40'], [self::inPlain($way['fee']), self::inPlain($way['given_back']), self::inPlain($way['reserve'])]);
        $this->assertCount(3, $way);
        $this->assertSame([['payments_not_here'], ['fee_unknown']], [$this->caseOf('payout_parts', 'po-2')->evidence['limits'], $this->caseOf('payout_parts', 'po-3')->evidence['limits']]);
    }

    public function test_an_order_paid_in_two_parts_agrees_and_one_paid_twice_does_not(): void
    {
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-10', '100', ['order_number' => '1001']);
        $this->charged($this->gate, 'p-2', '2026-05-11', '200', ['order_number' => '1001']);
        $this->ordered($this->shop, '1002', '40', '2026-05-10');
        $this->charged($this->gate, 'p-3', '2026-05-10', '40', ['order_number' => '1002']);
        $this->charged($this->gate, 'p-4', '2026-05-10', '40', ['order_number' => '1002']);
        $this->ordered($this->shop, '1003', '60', '2026-05-10', ['payment_state' => 'authorised']);
        $this->charged($this->gate, 'p-5', '2026-05-10', '60', ['order_number' => '1003', 'state' => 'authorised', 'captured' => '0']);
        $this->reconciled('2026-05-01', '2026-05-15');
        // المحجوزُ لم يُقبض، ولم يُعرف بعدُ كم يأخذ هذا المتجرُ عادةً
        $this->assertSame(['order_payment 1002 | 40 - 80 | open: discrepancy', 'order_payment 1003 | 60 - none | open: not_enough_evidence'], $this->cases());
        $this->assertSame([1, ['usual_days_unknown']], [$this->caseOf('order_payment', '1003')->evidence['authorised'], $this->caseOf('order_payment', '1003')->evidence['limits']]);

        $this->charged($this->gate, 'p-5', '2026-05-10', '60', ['order_number' => '1003', 'state' => 'expired', 'captured' => '0'], '2026-05-14T08:00:00Z');
        $this->ordered($this->shop, '1003', '60', '2026-05-10', ['state' => 'cancelled', 'payment_state' => 'failed'], '2026-05-14T08:00:00Z');
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->assertSame('order_payment 1003 | - - none | settled: gone', $this->cases()[1]);
    }

    /** تُترك أصغرُ قطعةٍ في العملة، وما فوقها فرق: فلسٌ في الدينار وهللةٌ في الريال */
    public function test_the_smallest_coin_is_let_go_and_no_more(): void
    {
        foreach ([['2001', 'KWD', '9.999'], ['2002', 'KWD', '9.998'], ['2003', 'SAR', '9.99'], ['2004', 'SAR', '9.98']] as [$key, $currency, $captured]) {
            $this->ordered($this->shop, $key, '10', '2026-05-10', ['currency' => $currency]);
            $this->charged($this->gate, "p-{$key}", '2026-05-10', $captured, ['order_number' => $key, 'currency' => $currency]);
        }
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->assertSame(['order_payment 2002 | 10 - 9.998 | open: discrepancy', 'order_payment 2004 | 10 - 9.98 | open: discrepancy'], $this->cases());
    }

    /** أُلغي وبقي مالُه عندنا، ورُدّ كلُّه، ورُدّ بعضُه وأُنقص الطلبُ بقدره */
    public function test_what_was_taken_for_an_order_that_no_longer_stands_is_a_difference_until_it_is_given_back(): void
    {
        $this->ordered($this->shop, '1001', '50', '2026-05-10', ['state' => 'cancelled']);
        $this->charged($this->gate, 'p-1', '2026-05-10', '50', ['order_number' => '1001']);
        $this->ordered($this->shop, '1002', '30', '2026-05-10', ['state' => 'cancelled']);
        $this->charged($this->gate, 'p-2', '2026-05-10', '30', ['order_number' => '1002', 'refunded' => '30']);
        $this->ordered($this->shop, '1003', '70', '2026-05-10', ['payment_state' => 'partly_refunded']);
        $this->charged($this->gate, 'p-3', '2026-05-10', '100', ['order_key' => '1003', 'order_number' => '1003', 'refunded' => '30']);
        $this->ordered($this->gate, '1003', '1', '2020-01-01');
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->assertSame('order_payment 1001 | 0 - 50 | open: discrepancy', $this->cases('order_payment')[0]);
        $this->assertNull($this->caseOf('order_payment', '1002'));
        $this->takeIn($this->gate, 'refunds', new \App\Support\Fabric\Contracts\Row('r-1', CarbonImmutable::parse('2026-05-12T08:00:00Z'), ['charge_key' => 'p-1', 'amount' => '50', 'currency' => 'KWD', 'state' => 'done', 'made_at' => '2026-05-12T08:00:00Z']));
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->assertSame('settled', $this->caseOf('order_payment', '1001')->state);
    }

    /** رقمٌ يحمله طلبان من متجرين: الدفعةُ لمن يطابق مبلغَها وحدَه، وإلا فلا أحد */
    public function test_a_payment_whose_number_stands_on_two_orders_is_the_ones_it_fits_and_nobodys_otherwise(): void
    {
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->ordered($this->other, '1001', '80', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-11', '80', ['order_number' => '1001']);
        $this->ordered($this->shop, '1002', '20', '2026-05-10');
        $this->ordered($this->other, '1002', '20', '2026-05-10');
        $this->charged($this->gate, 'p-2', '2026-05-11', '25', ['order_number' => '1002']);
        $payments = $this->app->make(\App\Support\Fabric\Reconcile\Payments::class);
        $sales = $this->app->make(\App\Support\Fabric\Reconcile\Sales::class)->of((string) $this->ours->id, array_map(fn (array $one): string => "source:{$one[0]->id}|{$one[1]}", [[$this->shop, '1001'], [$this->other, '1001'], [$this->shop, '1002'], [$this->other, '1002']]));
        $heard = array_map(static fn ($one): array => array_column($one->heard, 'key'), $payments->of((string) $this->ours->id, $sales));
        $this->assertCount(4, $heard);
        $this->assertSame(["source:{$this->other->id}|1001" => ['p-1']], array_filter($heard));
        // ومرّةً لبيعٍ واحدٍ من الأربعة: ما يُسأل عنه وحدَه لا يغيّر الجواب
        foreach ($sales as $sale) $this->assertSame($heard[$sale->ref()], array_column($payments->of((string) $this->ours->id, [$sale])[$sale->ref()]->heard, 'key'));
    }

    /** المتجرُ والبوّابةُ يذكران الدفعةَ نفسَها: تُسمع مرّة، ومن يُسمع يقرّره المالك */
    public function test_a_payment_two_tell_of_is_heard_once_and_the_owner_says_from_whom(): void
    {
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->charged($this->gate, 'p-1', '2026-05-10', '300', ['order_number' => '1001', 'fee' => '6']);
        $this->charged($this->shop, 'tx-1', '2026-05-10', '290', ['order_key' => '1001']);
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->assertSame([], $this->cases('order_payment'));

        $this->actingAs($this->owner);
        $desk = $this->app->make(Authorities::class);
        $company = (string) $this->ours->id;
        $desk->decide($this->owner, $company, Facts::PAID, '2026-01-01', null, [(string) $this->shop->id], 'المتجر أدقّ', $desk->seen($company, Facts::PAID, $desk->asked($this->owner, $company, Facts::PAID, '2026-01-01', null, [(string) $this->shop->id])));
        $this->app->forgetInstance(\App\Support\Fabric\Authority\Places::class);
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->assertSame(['order_payment 1001 | 300 - 290 | open: not_enough_evidence'], $this->cases('order_payment'));
        $this->assertSame([1, ['one_side_says_too_little']], [$this->caseOf('order_payment', '1001')->evidence['behind'], $this->caseOf('order_payment', '1001')->evidence['limits']]);
    }

    // ── أودو ──

    public function test_an_order_is_laid_next_to_its_order_in_the_books(): void
    {
        $books = $this->booksOf($this->ours);
        $this->booksWereRead($books, '2026-05-30 00:00:00');
        $day = ['order_day' => '2026-05-11'];
        $rows = [
            '1001' => ['300', '300', []], '1002' => ['100', '97.500', []], '1003' => ['50', '50', ['state' => 'cancel']], '1004' => ['60', '60', ['state' => 'draft']], '1005' => ['70', '70', []],
        ];
        foreach ($rows as $number => [$total, $booked, $as]) {
            $this->ordered($this->shop, (string) $number, $total, '2026-05-10', $number === 1002 ? ['shipping' => '2.500'] : ($number === 1005 ? ['state' => 'cancelled'] : []));
            $this->booked($books, (string) $number, $booked, $as + $day);
        }
        $this->reconciled('2026-05-10', '2026-05-10');
        // مبلغٌ آخرُ بالرقم نفسه: سؤالٌ، ولا يُقارَن حتى يقول شخصٌ إنه هو
        $this->assertNull($this->caseOf('order_books', '1002'));
        $question = $this->questions($this->ours)->sole();
        $this->actingAs($this->owner);
        $this->things()->link($question, $this->decides($question->fabric_entity_id));
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->assertSame([
            'order_books 1002 | 100 - 97.5 | open: discrepancy', 'order_books 1003 | 50 - 0 | open: discrepancy', 'order_books 1004 | 60 - none | open: not_enough_evidence', 'order_books 1005 | 0 - 70 | open: discrepancy',
        ], $this->cases('order_books'));
        $this->assertSame(['shipping', 1, 1], [$this->caseOf('order_books', '1002')->evidence['like'], $this->caseOf('order_books', '1003')->evidence['cancelled'], $this->caseOf('order_books', '1004')->evidence['quotes']]);

        // أُكّد العرضُ في أودو
        DB::table('odoo_sales_orders')->where('client_ref', '1004')->update(['state' => 'sale']);
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->assertSame('settled', $this->caseOf('order_books', '1004')->state);
    }

    /** ما لا أمرَ له في أودو حالةٌ واحدةٌ ليومه، وحيث يُقيَّد هذا المتجرُ عادةً لا غير */
    public function test_orders_that_did_not_reach_the_books_stand_in_one_case_for_their_day(): void
    {
        $books = $this->booksOf($this->ours);
        $this->booksWereRead($books, '2026-05-15 05:00:00');
        // متجرٌ آخرُ لا يُقيَّد طلبُه في أودو أبداً: ليس فيه نقص
        foreach (['x-1', 'x-2'] as $key) $this->ordered($this->other, $key, '9', '2026-05-12', ['number' => "9{$key}"]);
        foreach (range(1, 6) as $at) {
            $this->ordered($this->shop, "20{$at}", '10', "2026-05-0{$at}");
            $this->booked($books, "20{$at}", '10', ['order_day' => "2026-05-0{$at}"]);
        }
        $this->ordered($this->shop, '301', '20', '2026-05-12');
        $this->ordered($this->shop, '302', '30', '2026-05-12');
        $this->ordered($this->shop, '303', '99', '2026-05-12', ['state' => 'placed']);
        // له في أودو ما يشبهه وينتظر جواباً: لا يُقال إنه ناقص
        $this->ordered($this->shop, '304', '40', '2026-05-12');
        $this->booked($books, '304', '38', ['order_day' => '2026-05-12']);
        $this->ordered($this->shop, '305', '15', '2026-05-11');
        $this->ordered($this->shop, '306', '16', '2026-05-11');
        $this->booked($books, '306', '16', ['order_day' => '2026-05-11']);
        $this->reconciled('2026-05-01', '2026-05-15');
        $this->assertSame(['order_books day:2026-05-11 | 15 - none | open: discrepancy', 'order_books day:2026-05-12 | 50 - none | open: discrepancy'], $this->cases('order_books'));
        $case = $this->caseOf('order_books', 'day:2026-05-12');
        $this->assertSame([2, 0, 1, true], [$case->counted, $case->evidence['usual_days'], $case->evidence['asked'], $case->isOfADay()]);

        // قُيّد أحدُهما، ثم الآخر
        $this->booked($books, '301', '20', ['order_day' => '2026-05-13']);
        $this->reconciled('2026-05-12', '2026-05-12');
        $this->assertSame(['order_books day:2026-05-12 | 30 - none | open: discrepancy', 1], [$this->cases('order_books')[1], $this->caseOf('order_books', 'day:2026-05-12')->counted]);
        $this->booked($books, '302', '30', ['order_day' => '2026-05-13']);
        $this->booked($books, '305', '15', ['order_day' => '2026-05-13']);
        $this->reconciled('2026-05-11', '2026-05-12');
        // يومٌ اتّفق كلُّه، ويومٌ بقي منه سؤال: لم يبقَ ما يُقارن، ولا يُقال إنهما متطابقان
        $this->assertSame(['order_books day:2026-05-11 | - - none | settled: agreed', 'order_books day:2026-05-12 | - - none | settled: gone'], $this->cases('order_books'));
        $this->assertSame(['opened', 'moved', 'settled'], $this->steps($case));
    }

    /** مرآةٌ لم يكتمل أوّلُ استيرادها لا يُحكم بها، ويُسأل عنها مرّةً لا لكلِّ حالة */
    public function test_books_that_were_never_read_whole_say_nothing_and_are_asked_once(): void
    {
        $books = $this->booksOf($this->ours);
        foreach (range(1, 6) as $at) {
            $this->ordered($this->shop, "20{$at}", '10', "2026-05-0{$at}");
            $this->booked($books, "20{$at}", '10', ['order_day' => "2026-05-0{$at}"]);
            $this->ordered($this->shop, "30{$at}", '20', "2026-05-0{$at}");
        }
        $asked = 0;
        DB::listen(static function (QueryExecuted $q) use (&$asked): void {
            if (str_contains($q->sql, 'odoo_sync_cursors')) $asked++;
        });
        $this->reconciled('2026-05-01', '2026-05-06');
        $this->assertSame(array_map(static fn (int $at): string => "order_books day:2026-05-0{$at} | 20 - none | open: not_enough_evidence", range(1, 6)), $this->cases('order_books'));
        $this->assertSame(['not_read_that_far'], $this->caseOf('order_books', 'day:2026-05-03')->evidence['limits']);
        $this->assertLessThanOrEqual(2, $asked);
    }

    /** غيّر المصدرُ يومَ طلبٍ له حالة: الحالةُ تتبعه */
    public function test_a_case_follows_its_order_to_another_day(): void
    {
        $this->ordered($this->shop, '1002', '40', '2026-05-10');
        foreach (['p-3', 'p-4'] as $key) $this->charged($this->gate, $key, '2026-05-10', '40', ['order_number' => '1002']);
        $this->reconciled('2026-05-10', '2026-05-10');
        $id = $this->caseOf('order_payment', '1002')->id;
        $this->ordered($this->shop, '1002', '40', '2026-05-12', [], '2026-05-13T08:00:00Z');
        $this->reconciled('2026-05-10', '2026-05-10');
        $case = $this->caseOf('order_payment', '1002');
        $this->assertSame([$id, 'open', '2026-05-12'], [$case->id, $case->state, substr($case->on_day, 0, 10)]);
        $this->assertSame(['opened'], $this->steps($case));
    }

    public function test_two_companies_never_meet_and_nothing_is_looked_at_where_it_is_off(): void
    {
        $theirGate = $this->sourceOf($this->theirs, 'gate', ['kind' => 'payment_account']);
        $this->ordered($this->shop, '1001', '300', '2026-05-10');
        $this->charged($theirGate, 'p-1', '2026-05-10', '500', ['order_number' => '1001']);
        $this->ordered($this->strange, '1001', '40', '2026-05-10');
        foreach (['p-2', 'p-3'] as $key) $this->charged($this->gate, $key, '2026-05-10', '40', ['order_number' => '1001']);
        $this->reconciled('2026-05-10', '2026-05-10');
        $this->reconciled('2026-05-10', '2026-05-10', $this->theirs);
        $this->assertSame(['order_payment 1001 | 300 - 80 | open: discrepancy'], $this->cases('order_payment'));
        $this->assertSame([], $this->cases('order_payment', $this->theirs));
        $this->assertSame(0, DB::table('reconciliation_steps')->where('company_id', $this->theirs->id)->count());

        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'أُوقفت');
        $this->charged($this->gate, 'p-3', '2026-05-10', '41', ['order_number' => '1001', 'captured' => '41'], '2026-05-14T08:00:00Z');
        $this->app->make(\App\Support\Fabric\Reconcile\Reconciling::class)->on((string) $this->ours->id, ['2026-05-10']);
        $this->assertSame(['order_payment 1001 | 300 - 80 | open: discrepancy'], $this->cases('order_payment'));
    }
}
