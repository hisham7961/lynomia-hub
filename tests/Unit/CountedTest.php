<?php

namespace Tests\Unit;

use App\Support\Platform\Counted;
use PHPUnit\Framework\TestCase;

class CountedTest extends TestCase
{
    public function test_the_noun_follows_its_number(): void
    {
        foreach ([0 => '0 يوماً', 1 => 'يوم واحد', 2 => 'يومين', 3 => '3 أيّام', 10 => '10 أيّام', 11 => '11 يوماً', 99 => '99 يوماً',
            100 => '100 يوم', 102 => '102 يوم', 105 => '105 أيّام', 168 => '168 يوماً'] as $n => $text) {
            $this->assertSame($text, Counted::of($n, 'day'));
        }
        $this->assertSame('5 عملاء', Counted::of(5, 'customer'));
        $this->assertSame('صنفان', Counted::of(2, 'item'));
    }
}
