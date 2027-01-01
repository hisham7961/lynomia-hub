<?php

namespace Tests\Unit\Money;

use App\Support\Money\Percent;
use App\Support\Reports\Charts\Funnel;
use App\Support\Reports\Charts\SideBySide;
use App\Support\Reports\Charts\Tiles;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/** التقريبُ لا يغيّر جهةَ الرقم، والرسمُ لا يُخفي موجوداً ولا يُتمّ ناقصاً */
class PercentTest extends TestCase
{
    public function test_rounding_never_changes_the_side(): void
    {
        foreach ([['25', '200', '12.5'], ['0', '7', '0.0'], ['7', '7', '100.0'], ['-7', '7', '-100.0'], ['-4', '10000', '-0.04'], ['4', '10000', '0.04'], ['99990', '100020', '99.97'],
            ['-10004', '10000', '-100.04'], ['-1', '1000000000000', '-0.000001'], ['999999999999', '1000000000000', '99.999999'], ['1000000000001', '1000000000000', '100.000001']] as [$part, $of, $says]) {
            $this->assertSame($says, Percent::of(BigDecimal::of($part), BigDecimal::of($of)), "{$part} من {$of}");
        }
    }

    public function test_what_is_there_is_seen_and_what_lacks_is_not_whole(): void
    {
        $f = Funnel::of([['key' => 'a', 'name' => 'أ', 'value' => 5000], ['key' => 'b', 'name' => 'ب', 'value' => 4999], ['key' => 'c', 'name' => 'ج', 'value' => 1], ['key' => 'd', 'name' => 'د', 'value' => 0]]);
        $this->assertSame([100.0, 99.9, 0.1, 0.0], array_column($f, 'width'));

        $days = fn (string $v) => array_combine($k = array_map(fn (int $i) => sprintf('2026-06-%02d', $i), range(1, 7)), array_map(fn () => BigDecimal::of($v), $k));
        $of = fn (string $n, string $v) => ['key' => $n, 'name' => $n, 'days' => $days($v), 'from' => '2026-06-01', 'to' => '2026-06-07', 'currency' => 'KWD'];
        $s = SideBySide::of([$of('كبيرة', '90000'), $of('صغيرة', '0.005'), $of('بلا بيع', '0')]);
        $this->assertSame(['100.0', '4', '0'], array_map(fn (array $x) => $x['bars'][0]['tall'], $s['sets'][0]['items']));

        $t = Tiles::of([['key' => 'a', 'label' => 'أ', 'value' => '9999990'], ['key' => 'b', 'label' => 'ب', 'value' => '10']])['tiles'];
        $this->assertSame(['99.9999', 'أقلُّ من 0.1'], array_column($t, 'share'));
        foreach (['wide', 'slim'] as $at) $this->assertGreaterThan(0.2, $t[1][$at]['w'] * $t[1][$at]['h'] / 100, 'مربّعٌ لا يُرى');
    }
}
