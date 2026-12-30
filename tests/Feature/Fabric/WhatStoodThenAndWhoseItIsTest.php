<?php

namespace Tests\Feature\Fabric;

use App\Support\Fabric\Contracts\Row;
use Carbon\CarbonImmutable;
use Tests\Concerns\FabricWorld;
use Tests\TestCase;

/**
 * ما كان عليه السعرُ أو الميزانيةُ أو الحالةُ في يوم، ومن يرى ذلك.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/WhatStoodThenAndWhoseItIsTest.php
 */
class WhatStoodThenAndWhoseItIsTest extends TestCase
{
    use FabricWorld;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-03-20 09:00:00');
        $this->openTheFabric();
    }

    public function test_what_has_no_day_of_its_own_counts_for_the_one_it_was_last_told_on(): void
    {
        $offer = static fn (string $seen): Row => new Row('l', CarbonImmutable::parse($seen), ['product_key' => 'x', 'state' => 'live', 'price' => '5']);
        $this->takeIn($this->shop, 'listings', $offer('2026-03-01T10:00:00Z'));
        $this->assertTaken(['same' => 1], $this->takeIn($this->shop, 'listings', $offer('2026-03-09T10:00:00Z')));
        $this->assertSame('2026-03-09', $this->fact($this->shop, 'listings', 'l')->on_day);

        // ذهب فيُعدّ لآخر يومٍ كان فيه؛ وما وقع في يومٍ يبقى عليه
        $this->takeIn($this->shop, 'listings', $this->gone('l', '2026-03-10T08:00:00Z'));
        $this->takeIn($this->shop, 'orders', [$this->order('1', '2026-03-02T10:00:00Z'), $this->order('1', '2026-03-09T10:00:00Z')]);
        $this->assertSame(['2026-03-09', '2026-03-02'], [$this->fact($this->shop, 'listings', 'l')->on_day, $this->fact($this->shop, 'orders', '1')->on_day]);
    }
}
