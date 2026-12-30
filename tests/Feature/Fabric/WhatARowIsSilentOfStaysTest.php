<?php

namespace Tests\Feature\Fabric;

use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\BankWords;
use App\Support\Fabric\FactScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * الرسالةُ تقول ما تغيّر لا الشيءَ كلَّه: ما سكتت عنه هو ما قيل من قبل، وما قالته فارغاً لم يعد معروفاً.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/WhatARowIsSilentOfStaysTest.php. واختباراه الأخيران
 * لقارئ المزوّد وقارئ الملفّ، ومكانُهما مع فريقيهما.
 */
class WhatARowIsSilentOfStaysTest extends TestCase
{
    use FabricWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-10 09:00:00');
        $this->openTheFabric();
    }

    /** @param  array<string, mixed>  $values */
    private function word(string $seen, array $values, array $children = []): Row
    {
        return new Row('1', CarbonImmutable::parse($seen), ['placed_at' => '2026-03-02T09:00:00Z', 'state' => 'shipped', 'currency' => 'KWD', 'total' => '12.500', ...$values], $children);
    }

    public function test_a_field_stays_until_it_is_told_otherwise_and_one_that_is_told_empty_is_unknown(): void
    {
        $who = $this->customer('a@mail.example');
        $this->takeIn($this->shop, 'orders', $this->order('1', values: ['is_test' => true, 'payment_state' => 'paid', 'tax' => '1.5', 'customer' => $who]));

        $this->assertTaken(['changed' => 1], $this->takeIn($this->shop, 'orders', $this->word('2026-03-02T11:00:00Z', []), Taking::MESSAGE));
        $fact = $this->fact($this->shop, 'orders', '1');
        $this->assertSame(['shipped', true, 'paid', '1.500000', $who, '10.000000'], [$fact->state, $fact->is_test, $fact->payment_state, $fact->tax, $fact->customer, $fact->goods]);
        // مالُ التجربة ليس مالاً، مهما قلّ ما تقوله الرسالة
        $this->assertSame(0, FactScope::forCompany('orders', (string) $this->ours->id)->count());

        // والرسالةُ نفسُها ثانيةً لا جديد
        $this->assertTaken(['same' => 1], $this->takeIn($this->shop, 'orders', $this->word('2026-03-02T11:00:00Z', []), Taking::MESSAGE));

        $this->assertTaken(['changed' => 1], $this->takeIn($this->shop, 'orders', $this->word('2026-03-02T12:00:00Z', ['tax' => null, 'payment_state' => '']), Taking::MESSAGE));
        $fact = $this->fact($this->shop, 'orders', '1');
        $this->assertSame([null, null, true, $who], [$fact->tax, $fact->payment_state, $fact->is_test, $fact->customer]);
    }

    public function test_a_part_keeps_what_its_row_does_not_speak_of(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order('1', children: ['order_lines' => [['key' => 'a', 'sku' => 'ABC', 'quantity' => 2, 'cost' => '3'], ['key' => 'b', 'sku' => 'DEF', 'quantity' => 1]]]));
        $this->takeIn($this->shop, 'orders', $this->word('2026-03-02T11:00:00Z', [], ['order_lines' => [['key' => 'a', 'quantity' => 1], ['key' => 'c', 'quantity' => 4]]]), Taking::MESSAGE);

        $lines = array_map(static fn (object $line): array => [$line->key, $line->sku, $line->quantity, $line->cost], $this->parts('order_lines'));
        $this->assertSame([['a', 'ABC', '1.0000', '3.000000'], ['c', null, '4.0000', null]], $lines);

        $this->takeIn($this->shop, 'orders', $this->word('2026-03-02T12:00:00Z', [], ['order_lines' => [['key' => 'a', 'quantity' => 1, 'sku' => null]]]), Taking::MESSAGE);
        [$line] = $this->parts('order_lines');
        $this->assertSame([null, '3.000000'], [$line->sku, $line->cost]);
    }

    public function test_an_amount_stays_in_the_currency_it_was_told_in_or_it_does_not_stay(): void
    {
        $price = static fn (string $seen, array $values): Row => new Row('l', CarbonImmutable::parse($seen), ['product_key' => 'p', 'state' => 'live', ...$values]);
        $this->takeIn($this->shop, 'listings', $price('2026-03-02T10:00:00Z', ['price' => '50', 'was_price' => '70', 'currency' => 'SAR']));

        // سكت عن عملته فهو بما قيل له، لا بعملة المتجر
        $this->takeIn($this->shop, 'listings', $price('2026-03-03T10:00:00Z', ['price' => '45']));
        $fact = $this->fact($this->shop, 'listings', 'l');
        $this->assertSame(['45.000000', '70.000000', 'SAR'], [$fact->price, $fact->was_price, $fact->currency]);

        // قيل الآن بأخرى: سبعون القديمةُ كانت ستُقرأ سبعين من الجديدة
        $this->takeIn($this->shop, 'listings', $price('2026-03-04T10:00:00Z', ['price' => '12', 'currency' => 'USD']));
        $fact = $this->fact($this->shop, 'listings', 'l');
        $this->assertSame(['12.000000', null, 'USD'], [$fact->price, $fact->was_price, $fact->currency]);
    }

    public function test_an_older_row_is_filled_with_what_was_known_then_and_not_with_what_came_since(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order('1', '2026-03-02T10:00:00Z', ['tax' => '1']));
        $this->takeIn($this->shop, 'orders', $this->order('1', '2026-03-02T12:00:00Z', ['tax' => '2', 'state' => 'delivered']));
        $this->assertTaken(['older' => 1], $this->takeIn($this->shop, 'orders', $this->word('2026-03-02T11:00:00Z', []), Taking::MESSAGE));

        $body = json_decode(DB::table('fabric_records')->where('company_id', $this->ours->id)->where('revision', 3)->value('body'), true);
        $this->assertSame(['shipped', '1'], [$body['state'], $body['tax']]);
        $this->assertSame('delivered', $this->fact($this->shop, 'orders', '1')->state);
    }

    public function test_what_comes_back_is_what_it_was_and_the_text_of_a_bank_stays_closed(): void
    {
        $this->takeIn($this->shop, 'orders', $this->order('1', values: ['is_test' => true]));
        $this->takeIn($this->shop, 'orders', $this->gone('1', '2026-03-03T10:00:00Z'));
        $this->takeIn($this->shop, 'orders', $this->word('2026-03-04T10:00:00Z', []), Taking::MESSAGE);
        $this->assertTrue($this->fact($this->shop, 'orders', '1')->is_test);

        $movement = static fn (string $seen, array $values): Row => new Row('m', CarbonImmutable::parse($seen), ['state' => 'pending', 'booked_on' => '2026-03-02', 'amount' => '-5', 'kind' => 'transfer', ...$values]);
        $this->takeIn($this->shop, 'movements', $movement('2026-03-02T10:00:00Z', ['about' => 'Invented rent']));
        $this->takeIn($this->shop, 'movements', $movement('2026-03-03T10:00:00Z', ['state' => 'booked']));
        $fact = $this->fact($this->shop, 'movements', 'm');
        $this->assertSame('booked', $fact->state);
        $this->assertSame([$fact->id => 'Invented rent'], BankWords::of('movements', [$fact->id], $this->owner));

        $this->takeIn($this->shop, 'movements', $movement('2026-03-04T10:00:00Z', ['about' => null]));
        $this->assertNull($this->fact($this->shop, 'movements', 'm')->about);
    }
}
