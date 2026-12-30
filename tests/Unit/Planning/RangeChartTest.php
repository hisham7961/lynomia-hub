<?php

namespace Tests\Unit\Planning;

use App\Support\Insights\Planning\RangeChart;
use PHPUnit\Framework\TestCase;

/** محورُ الرسم: كسورُه بقدر خطوته، فلا يُكتب 0.25 على علامةٍ مكانُها 0.20 */
class RangeChartTest extends TestCase
{
    /** @return list<string> */
    private static function ticks(string ...$values): array
    {
        return array_column(RangeChart::of(array_map(fn (string $v) => ['label' => '', 'actual' => $v], array_values($values)))['ticks'], 'text');
    }

    public function test_the_axis_is_written_with_as_many_decimals_as_its_step(): void
    {
        $this->assertSame(['0', '5,000', '10,000', '15,000'], self::ticks('0', '12500.750'));
        $this->assertSame(['0', '2', '4', '6'], self::ticks('1.250', '5.125'));
        $this->assertSame(['0.0', '0.2', '0.4', '0.6'], self::ticks('0.100', '0.550'));
        $this->assertSame(['0.00', '0.05', '0.10', '0.15'], self::ticks('0.010', '0.125'));
        $this->assertSame(['0.000', '0.005', '0.010'], self::ticks('0.001', '0.010'));
        $this->assertSame(['−500', '0', '500', '1,000'], array_map(fn (string $t) => str_replace('-', '−', $t), self::ticks('-300', '1000')));
    }

    public function test_nothing_is_drawn_from_one_point_or_from_no_numbers(): void
    {
        $this->assertNull(RangeChart::of([['label' => 'أ', 'actual' => '5']]));
        $this->assertNull(RangeChart::of([['label' => 'أ', 'actual' => null], ['label' => 'ب']]));
    }
}
