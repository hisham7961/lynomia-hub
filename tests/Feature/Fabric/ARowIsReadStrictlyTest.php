<?php

namespace Tests\Feature\Fabric;

use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;
use App\Models\Connect\ConnectSource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * ما ليس مبلغاً يُردّ بسببه، ولا يصير صفراً ولا تخميناً ولا يوقف صفَّ غيره.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/ARowIsReadStrictlyTest.php
 */
class ARowIsReadStrictlyTest extends TestCase
{
    use FabricWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 09:00:00');
        $this->openTheFabric();
    }

    /** @return array<string, array{array<string, mixed>, string, string}> */
    public static function broken(): array
    {
        return [
            'كلمةٌ مكان مبلغ' => [['total' => 'free'], 'not_an_amount', 'total'],
            'شرطةٌ مكان مبلغ' => [['tax' => '-'], 'not_an_amount', 'tax'],
            'مبلغٌ بفاصلةٍ لم تُذكر' => [['total' => '1,234.50'], 'not_an_amount', 'total'],
            'مبلغٌ بجانبه عملتُه' => [['total' => '12 KWD'], 'not_an_amount', 'total'],
            'نعم مكان مبلغ' => [['total' => true], 'not_an_amount', 'total'],
            'قائمةٌ مكان مبلغ' => [['total' => ['12']], 'not_an_amount', 'total'],
            'مبلغٌ لا يتّسع له عمود' => [['total' => '123456789012345'], 'too_large', 'total'],
            'فراغٌ فيما لا بدّ منه' => [['total' => ''], 'field_missing', 'total'],
            'حالةٌ لم توصف' => [['state' => 'pending'], 'word_unknown', 'state'],
            'يومٌ مكان لحظة' => [['placed_at' => '2026-03-02'], 'not_a_moment', 'placed_at'],
            'شهرٌ لا وجودَ له' => [['placed_at' => '2026-13-02T10:00:00Z'], 'not_a_moment', 'placed_at'],
            'اسمُ بلدٍ مكان رمزه' => [['country' => 'Kuwait'], 'not_a_country', 'country'],
            'رمزٌ ليس عملة' => [['currency' => 'KD'], 'not_a_currency', 'currency'],
            'خريطةٌ داخل خريطة' => [['refs' => ['invoice' => ['7']]], 'not_a_map', 'refs'],
            'ربّما' => [['is_test' => 'maybe'], 'not_a_flag', 'is_test'],
        ];
    }

    #[DataProvider('broken')]
    public function test_a_row_that_breaks_its_dataset_is_turned_down_and_holds_up_nobody(array $values, string $why, string $field): void
    {
        $taken = $this->takeIn($this->shop, 'orders', [$this->order('1'), $this->order('2', values: $values), $this->order('3')]);
        $this->assertSame([3, 2, [['key' => '2', 'why' => $why, 'field' => $field]]], [$taken->seen, $taken->fresh, $taken->refused]);
        $this->assertNull($this->fact($this->shop, 'orders', '2'));
    }

    public function test_a_broken_part_turns_the_whole_row_down_and_says_which(): void
    {
        $lines = static fn (array ...$lines): array => ['order_lines' => $lines];
        $taken = $this->takeIn($this->shop, 'orders', [
            $this->order('1', children: $lines(['key' => 'a', 'quantity' => 'two'])),
            $this->order('2', children: $lines(['key' => 'a', 'quantity' => 1], ['key' => 'a', 'quantity' => 1])),
            $this->order('3', children: $lines(['quantity' => 1])),
            $this->order('4', children: ['payout_items' => []]),
        ]);
        $this->assertSame([['not_a_number', 'order_lines.quantity'], ['key_twice', 'order_lines.key'], ['key_missing', 'order_lines.key'], ['part_unknown', 'payout_items']], array_map(static fn (array $one): array => [$one['why'], $one['field']], $taken->refused));
        $this->assertSame(0, DB::table('fabric_records')->where('company_id', $this->ours->id)->count());
    }

    public function test_what_was_not_told_is_not_a_nought(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order(values: ['tax' => '', 'reduction' => null, 'shipping' => '0', 'is_first_order' => null]));
        $fact = $this->fact($this->shop, 'orders', '1001');
        $this->assertSame([null, null, '0.000000', null], [$fact->tax, $fact->reduction, $fact->shipping, $fact->is_first_order]);
        $this->assertArrayNotHasKey('tax', json_decode(DB::table('fabric_records')->where('company_id', $this->ours->id)->value('body'), true));
    }

    public function test_a_number_of_the_thing_is_never_taken_for_a_telephone(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order(values: ['number' => '0000012345678'], children: ['order_lines' => [['key' => 'a', 'sku' => '009651234567', 'barcode' => '00012345678905', 'quantity' => 1]]]));
        [$line] = $this->parts('order_lines');
        $this->assertSame(['0000012345678', '009651234567', '00012345678905'], [$this->fact($this->shop, 'orders', '1001')->number, $line->sku, $line->barcode]);
    }

    public function test_an_amount_is_in_the_currency_of_its_row_or_of_its_source_or_it_is_none(): void
    {
        $silent = $this->sourceOf($this->ours, 'silent', ['currency' => null]);
        $charge = static fn (array $values): Row => new Row('c1', CarbonImmutable::parse('2026-03-02T10:00:00Z'), ['state' => 'captured', 'amount' => '5', 'made_at' => '2026-03-02T10:00:00Z', ...$values]);

        $this->assertSame([['key' => 'c1', 'why' => 'currency_unknown', 'field' => 'currency']], $this->takeIn($silent, 'charges', $charge([]))->refused);
        $this->assertSame([], $this->takeIn($silent, 'charges', $charge(['currency' => 'aed']))->refused);
        $this->assertSame('AED', $this->fact($silent, 'charges', 'c1')->currency);
        $this->takeIn($this->shop, 'charges', $charge([]));
        $this->assertSame('KWD', $this->fact($this->shop, 'charges', 'c1')->currency);

        // ما كانت به الحركةُ قبل الصرف بعملةٍ أخرى بطبيعته: عملةُ الحساب لا تقول عنه شيئاً
        $movement = new Row('m1', null, ['state' => 'booked', 'booked_on' => '2026-03-02', 'amount' => '-30.100', 'kind' => 'card', 'original_amount' => '-98.50']);
        $this->assertSame([['key' => 'm1', 'why' => 'currency_unknown', 'field' => 'original_currency']], $this->takeIn($this->shop, 'movements', $movement)->refused);
    }

    public function test_an_amount_is_kept_as_it_was_told_to_its_last_digit(): void
    {
        $cost = new Row('1', null, ['on_day' => '2026-03-02', 'service' => 'Invented cloud', 'category' => 'compute', 'kind' => 'usage', 'currency' => 'USD', 'amount' => '0.0000123450', 'used' => 1.0E-5]);
        $this->takeIn($this->shop, 'cost_lines', $cost);
        $fact = $this->fact($this->shop, 'cost_lines', '1');
        $this->assertSame(['0.000012', '0.00001000'], [$fact->amount, $fact->used]);
        $this->assertSame('0.000012345', json_decode(DB::table('fabric_records')->where('company_id', $this->ours->id)->value('body'), true)['amount']);
    }

    public function test_a_moment_counts_for_the_day_of_the_company_and_a_day_for_the_day_that_was_told(): void
    {
        // العاشرةُ والنصفُ مساءً في لندن هي اليومُ التالي في الكويت. وبلا منطقةٍ يُقرأ بساعة المصدر
        $abroad = $this->sourceOf($this->ours, 'abroad', ['zone' => 'America/Los_Angeles']);
        $this->takeIn($this->shop, 'orders', $this->order(values: ['placed_at' => '2026-03-02T22:30:00+00:00']));
        $this->takeIn($abroad, 'orders', $this->order(values: ['placed_at' => '2026-03-02 22:30:00']));
        $this->assertSame(['2026-03-03', '2026-03-03'], [$this->fact($this->shop, 'orders', '1001')->on_day, $this->fact($abroad, 'orders', '1001')->on_day]);
        $this->assertSame('2026-03-03 06:30:00.000000', $this->fact($abroad, 'orders', '1001')->placed_at);

        $this->takeIn($abroad, 'ad_days', new Row('d', null, ['on_day' => '2026-03-02', 'campaign_key' => 'c', 'spend' => '1']));
        $this->assertSame('2026-03-02', $this->fact($abroad, 'ad_days', 'd')->on_day);
    }

    public function test_a_clock_that_is_ahead_does_not_shut_out_what_comes_after_it(): void
    {
        $taken = $this->takeIn($this->shop, 'orders', $this->order(seen: '2036-03-02T10:00:00Z'));
        $this->assertSame([['key' => '1001', 'why' => 'moment_ahead', 'field' => 'seen_at']], $taken->refused);
    }

    public function test_a_source_that_was_given_away_meanwhile_brings_nothing_in(): void
    {
        $scope = SourceScope::of($this->shop);
        ConnectSource::query()->whereKey($this->shop->id)->update(['state' => ConnectSource::ENDED, 'ended_at' => now()]);
        $taken = $this->app->make(TakesFactsIn::class)->take($scope, 'orders', [$this->order()], new Taking('full', 'invented', 1));
        $this->assertSame([0, 'source_not_given'], [$taken->fresh, $taken->refused[0]['why']]);
        $this->assertSame(0, DB::table('fabric_records')->where('company_id', $this->ours->id)->count());
    }

    public function test_a_company_that_has_it_closed_takes_nothing_in_and_loses_nothing(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order('1'));
        CompanyFeatures::set($this->owner, FactScope::FEATURE, (string) $this->ours->id, false, 'إيقاف');
        $taken = $this->takeIn($this->shop, 'orders', [$this->order('1', '2026-03-05T10:00:00Z', ['state' => 'shipped']), $this->order('2')], Taking::FULL, $this->days('2026-03-01', '2026-03-09'));
        $this->assertSame([0, 0, ['not_open', 'not_open']], [$taken->fresh, $taken->gone, array_column($taken->refused, 'why')]);
        $this->assertSame(['placed', null], [$this->fact($this->shop, 'orders', '1')->state, $this->fact($this->shop, 'orders', '1')->gone_at]);
        // والشركةُ الأخرى على حالها
        $this->assertTaken(['fresh' => 1], $this->takeIn($this->strange, 'orders', $this->order('1')));
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, string, string}> */
    public static function atTheEdge(): array
    {
        return [
            'مبلغٌ يُقرَّب إلى خانةٍ زائدة' => [['total' => '99999999999999.9999999'], [], 'too_large', 'total'],
            'كميّةٌ كذلك' => [[], ['order_lines' => [['key' => 'a', 'quantity' => '99999999999999.99999']]], 'too_large', 'order_lines.quantity'],
            'توابعُ ليست قائمة' => [[], ['order_lines' => null], 'not_a_list', 'order_lines'],
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $children
     */
    #[DataProvider('atTheEdge')]
    public function test_what_no_column_holds_is_turned_down_alone(array $values, array $children, string $why, string $field): void
    {
        $taken = $this->takeIn($this->shop, 'orders', [$this->order('1'), $this->order('2', values: $values, children: $children), $this->order('3')]);
        $this->assertSame([2, [['key' => '2', 'why' => $why, 'field' => $field]]], [$taken->fresh, $taken->refused]);
    }

    public function test_the_largest_amount_a_column_holds_goes_in(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order('1', values: ['total' => '-99999999999999.999999']));
        // SQLite تحفظ المبلغَ كسراً فتضيع آخرُ خاناته، والسجلُّ يحمله نصّاً على المحرّكين
        if (DB::getDriverName() === 'mysql') $this->assertSame('-99999999999999.999999', $this->fact($this->shop, 'orders', '1')->total);
        $this->assertSame('-99999999999999.999999', json_decode(DB::table('fabric_records')->where('company_id', $this->ours->id)->value('body'), true)['total']);
    }

    public function test_a_state_from_no_year_of_ours_is_turned_down_alone(): void
    {
        foreach ([CarbonImmutable::create(0, 1, 1), CarbonImmutable::create(-5, 1, 1), CarbonImmutable::create(1899, 12, 31)] as $nth => $at) {
            $taken = $this->takeIn($this->shop, 'orders', [$this->order("a{$nth}"), new Row("b{$nth}", $at, $this->order()->values)]);
            $this->assertSame([1, 'not_a_moment', 'seen_at'], [$taken->fresh, $taken->refused[0]['why'], $taken->refused[0]['field']]);
        }
    }

    public function test_a_number_that_cannot_be_one_does_not_hold_up_a_whole_reading(): void
    {
        $whole = $this->days('2026-03-01', '2026-03-09');
        $this->takeIn($this->shop, 'orders', [$this->order('1'), $this->order('2')]);
        $taken = $this->takeIn($this->shop, 'orders', [$this->order('1'), new Row("\xff\xfe", null, $this->order()->values), new Row("a\0b", null, $this->order()->values)], Taking::FULL, $whole);
        $this->assertSame([1, 1, ['key_not_usable', 'key_not_usable']], [$taken->same, $taken->gone, array_column($taken->refused, 'why')]);
        $this->assertNotNull($this->fact($this->shop, 'orders', '2')->gone_at);
    }

    public function test_a_day_no_month_has_is_no_moment_either(): void
    {
        foreach (['2026-02-31T10:00:00Z', '2026-06-31 10:00', '2025-02-29T10:00:00+03:00'] as $said) {
            $this->assertSame([['key' => '1', 'why' => 'not_a_moment', 'field' => 'placed_at']], $this->takeIn($this->shop, 'orders', $this->order('1', values: ['placed_at' => $said]))->refused);
        }

        $this->assertSame([], $this->takeIn($this->shop, 'orders', $this->order('1', values: ['placed_at' => '2028-02-29T10:00:00Z']))->refused);
    }

    public function test_what_was_paid_out_or_is_to_be_collected_is_not_given_a_currency_by_guess(): void
    {
        $parcel = static fn (array $values): Row => new Row('p', null, ['direction' => 'out', 'state' => 'made', 'made_at' => '2026-03-02T09:00:00Z', 'cod_amount' => '100', ...$values]);
        $this->assertSame([['key' => 'p', 'why' => 'currency_unknown', 'field' => 'cod_currency']], $this->takeIn($this->shop, 'parcels', $parcel(['price' => '20', 'currency' => 'SAR']))->refused);
        $this->assertSame([], $this->takeIn($this->shop, 'parcels', $parcel(['price' => '2', 'currency' => 'KWD']))->refused);
        $this->assertSame('KWD', $this->fact($this->shop, 'parcels', 'p')->cod_currency);

        $charge = new Row('c', null, ['state' => 'captured', 'amount' => '100', 'currency' => 'SAR', 'made_at' => '2026-03-02T09:00:00Z', 'paid_amount' => '97']);
        $this->assertSame('paid_currency', $this->takeIn($this->shop, 'charges', $charge)->refused[0]['field']);
        $this->assertSame([], $this->takeIn($this->shop, 'charges', new Row('c', null, [...$charge->values, 'paid_currency' => 'SAR']))->refused);
    }

    public function test_the_parts_of_a_price_are_amounts_and_none_takes_the_place_of_another(): void
    {
        $parcel = fn (array $parts): array => $this->takeIn($this->shop, 'parcels', new Row('p', null, ['direction' => 'out', 'state' => 'made', 'made_at' => '2026-03-02T09:00:00Z', 'price' => '4', 'price_parts' => $parts]))->refused;
        $this->assertSame(['not_an_amount', 'not_an_amount', 'name_twice'], [$parcel(['way' => 'free'])[0]['why'], $parcel(['tax' => '1,250.00'])[0]['why'], $parcel(['Fuel surcharge' => '1.5', 'fuel_surcharge' => '1.5'])[0]['why']]);
        $this->assertSame([], $parcel(['Fuel surcharge' => '1.50', 'way' => 2.5]));
        $kept = json_decode($this->fact($this->shop, 'parcels', 'p')->price_parts, true);
        $this->assertSame([2, '1.5', '2.5'], [count($kept), $kept['fuel_surcharge'], $kept['way']]);

        // واسمان لغير مبلغٍ يقولان الشيءَ نفسَه واحد
        $this->assertSame('name_twice', $this->takeIn($this->shop, 'orders', $this->order('1', values: ['refs' => ['Invoice' => 'A1', 'invoice' => 'A2']]))->refused[0]['why']);
        $this->assertSame([], $this->takeIn($this->shop, 'orders', $this->order('1', values: ['refs' => ['Invoice' => 'A1', 'invoice' => 'A1']]))->refused);
    }

    public function test_one_number_is_one_thing_whatever_space_stands_around_it(): void
    {
        $taken = $this->takeIn($this->shop, 'orders', [$this->order('1001'), $this->order("1001\u{A0}"), $this->order("\u{200F} 1001 "), $this->order('A 7'), $this->order("A\u{A0}7")]);
        $this->assertSame([2, 3], [$taken->fresh, $taken->same]);
        $this->assertTaken(['same' => 1, 'gone' => 1], $this->takeIn($this->shop, 'orders', [$this->order("1001\u{A0}")], Taking::FULL, $this->days('2026-03-01', '2026-03-09')));
    }
}
