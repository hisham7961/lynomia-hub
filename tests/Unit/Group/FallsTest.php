<?php

namespace Tests\Unit\Group;

use App\Support\Group\Falls;
use App\Support\Group\GroupLines;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;

/**
 * أ الأمُّ وب وج شركتان. كلُّ سطرٍ [بندُه، شركتُه، مدينٌ موجبٌ ودائنٌ سالب]، والجوابُ ما يتغيّر من صافي أصول كلٍّ منها.
 * أثرُ القيد في صافي الأصول مجموعُ أرصدته، ويجب أن يقع كلُّه.
 */
class FallsTest extends TestCase
{
    /** باليد: أصغرُ ما يُكتب من كلِّ أمرٍ، وعلى من يقع */
    private const EACH = [
        'ربحٌ لم يتحقّق، باعت ب لأ' => [[['income', 'ب', 10], ['asset_current', 'أ', -10]], ['ب' => '-10']],
        'ربحٌ لم يتحقّق، باعت ج لب' => [[['income', 'ج', 7], ['asset_current', 'ب', -7]], ['ج' => '-7']],
        'توزيعُ ب وصل أ' => [[['income_other', 'أ', 80], ['equity', 'ب', -80]], []],
        'توزيعُ ج وصل ب وأ' => [[['income_other', 'أ', 33], ['income_other', 'ب', 22], ['equity', 'ج', -55]], []],
        'توزيعُ ب في الطريق إلى أ' => [[['asset_cash', 'أ', 64], ['equity', 'ب', -64]], ['أ' => '64']],
        'توزيعُ ج في الطريق إلى ب' => [[['asset_cash', 'ب', 41], ['equity', 'ج', -41]], ['ب' => '41']],
        'دينٌ بين ب وج' => [[['liability_payable', 'ب', 29], ['asset_receivable', 'ج', -29]], []],
    ];

    /** @param list<array{0: string, 1: ?string, 2: int}> $lines @return array<string, mixed> */
    private static function entry(array $lines, string $kind = 'other', ?string $subject = null): array
    {
        return ['kind' => $kind, 'subject' => $subject, 'lines' => array_map(fn (array $l) => ['line' => $l[0], 'company' => $l[1], 'debit' => (string) max($l[2], 0), 'credit' => (string) max(-$l[2], 0)], $lines)];
    }

    /** @param list<array{0: string, 1: ?string, 2: int}> $lines @return array<string, string>|null */
    private static function said(array $lines, string $kind = 'other', ?string $subject = null): ?array
    {
        $x = Falls::of(self::entry($lines, $kind, $subject), new GroupLines());
        if ($x === null) return null;
        $out = array_map('strval', array_filter(array_map(fn (array $v) => $v['worth'], $x), fn (BigDecimal $v) => ! $v->isZero()));
        ksort($out);

        return $out;
    }

    public function test_each_matter_alone(): void
    {
        foreach (self::EACH as $what => [$lines, $want]) $this->assertSame($want, self::said($lines), $what);
    }

    /** أيُّ اثنين أو ثلاثةٍ منها في قيدٍ واحد كما هي في قيودها، بأيِّ ترتيب، ويقع كلُّ أثرها */
    public function test_matters_written_together_are_what_they_are_apart(): void
    {
        $all = array_values(self::EACH);
        $n = count($all);
        $tried = 0;
        for ($m = 1; $m < (1 << $n); $m++) {
            $some = array_filter($all, fn (int $i) => ($m >> $i & 1) === 1, ARRAY_FILTER_USE_KEY);
            if (count($some) < 2 || count($some) > 3) continue;
            $lines = array_merge(...array_column($some, 0));
            $want = [];
            foreach ($some as [, $of]) foreach ($of as $c => $v) $want[$c] = (string) BigDecimal::of($want[$c] ?? 0)->plus($v);
            $want = array_filter($want, fn (string $v) => $v !== '0');
            ksort($want);
            foreach ([$lines, array_reverse($lines)] as $x) $this->assertSame($want, self::said($x), implode(' + ', array_keys(array_filter(array_combine(array_keys(self::EACH), range(0, $n - 1)), fn (int $i) => ($m >> $i & 1) === 1))));
            $moved = array_sum(array_map(fn (array $l) => str_starts_with($l[0], 'asset') || str_starts_with($l[0], 'liability') ? $l[2] : 0, $lines));
            $this->assertSame($moved, array_sum(array_map('intval', self::said($lines))));
            $tried++;
        }
        $this->assertSame(56, $tried);
    }

    /** توزيعٌ وصل بعضُه: 30 دخلت ربحَ أ و50 في الطريق إليها. وربحٌ فوق التوزيع في سطرٍ واحد */
    public function test_one_matter_in_three_places(): void
    {
        $this->assertSame(['أ' => '50'], self::said([['income_other', 'أ', 30], ['asset_cash', 'أ', 50], ['equity', 'ب', -80]]));
        $this->assertSame(['أ' => '-10'], self::said([['income_other', 'أ', 90], ['equity', 'ب', -80], ['asset_current', 'ج', -10]]));
    }

    /** ما يُقرأ بوجهين لا يُختار له وجه */
    public function test_what_reads_two_ways_is_not_guessed(): void
    {
        $this->assertNull(self::said([['income_other', 'أ', 80], ['equity', 'ب', -80], ['income', 'ب', 80], ['asset_current', 'أ', -80]]));
        $this->assertNull(self::said([['equity', null, 10], ['asset_cash', 'ب', -6], ['asset_cash', 'أ', -4]]));
        $this->assertNull(self::said([['income', 'أ', 50], ['income', 'ب', 45], ['equity', 'ج', -80], ['asset_current', 'ج', -15]]));
        $this->assertSame(['ب' => '-10'], self::said([['equity', null, 10], ['asset_cash', 'ب', -10]]));
    }

    /** شراءُ ج بـ350 من ب، وشهرتُه 50: من ب ما دفعت، ولا شيءَ من ج. وما جُمع معه يبقى كما هو */
    public function test_a_purchase_with_something_else_in_it(): void
    {
        $buy = [['equity', 'ج', 300], ['asset_non_current', 'ج', 50], ['asset_cash', 'ب', -350]];
        $this->assertSame(['ب' => '-350'], self::said($buy, 'investment', 'ج'));
        $this->assertSame(['ب' => '-350', 'ج' => '-7'], self::said([...$buy, ...self::EACH['ربحٌ لم يتحقّق، باعت ج لب'][0]], 'investment', 'ج'));
        $this->assertSame(['ب' => '-350'], self::said([...$buy, ['income_other', 'أ', 80], ['equity', 'ج', -80]], 'investment', 'ج'));
    }

    /** تسعةُ أمورٍ في ثمانيةَ عشرَ سطراً: كما هي في قيودها، ولا يُجمع بعضُها إلى بعض */
    public function test_a_long_one_is_not_added_up(): void
    {
        $long = [['income_other', 'ب', 1000003], ['equity', 'ج', -1000003], ['asset_cash', 'أ', 2000029], ['equity', 'ج', -2000029], ['asset_current', 'أ', 4000037], ['expense_direct_cost', 'ب', -4000037], ['asset_current', 'أ', 8000009], ['expense_direct_cost', 'ب', -8000009], ['asset_current', 'أ', 16000057], ['expense_direct_cost', 'ب', -16000057],
            ['expense', 'ج', 32000011], ['liability_payable', 'ج', -32000011], ['asset_receivable', 'ج', 64000031], ['asset_current', 'ج', -64000031], ['asset_cash', 'ب', 128000003], ['liability_payable', 'أ', -128000003], ['expense', 'أ', 256000001], ['asset_cash', 'أ', -256000001]];
        $this->assertCount(Falls::MOST, $long);
        $this->assertSame(['أ' => '-253999972', 'ب' => '28000103', 'ج' => '-32000011'], self::said($long));
        $this->assertFalse(Falls::isTooLong(self::entry($long), new GroupLines()));
        // وما زاد لا يُقال فيه شيء. وبلا ملكيّةٍ لا حدّ، والسطرُ الفارغُ ليس سطراً
        $more = [...$long, ['expense', 'ب', 5], ['asset_cash', 'ب', -5]];
        $this->assertTrue(Falls::isTooLong(self::entry($more), new GroupLines()));
        $this->assertNull(self::said($more));
        $this->assertFalse(Falls::isTooLong(self::entry([...$long, ['expense', 'ب', 0]]), new GroupLines()));
        $plain = array_merge(...array_fill(0, 15, [['expense', 'ب', 5], ['asset_cash', 'ب', -5]]));
        $this->assertFalse(Falls::isTooLong(self::entry($plain), new GroupLines()));
        $this->assertSame(['ب' => '-75'], self::said($plain));
        $this->assertTrue(Falls::isTooLong(self::entry($plain, 'investment', 'ب'), new GroupLines()));
    }

    /** مبالغُ متساويةٌ كثيرة، وكسورٌ، وأكبرُ ما يُكتب: في وقتٍ معقول */
    public function test_equal_amounts_and_fractions_and_the_largest(): void
    {
        $at = microtime(true);
        $same = array_merge(...array_fill(0, 9, [['asset_cash', 'أ', 1], ['equity', 'ب', -1]]));
        $this->assertSame(['أ' => '9'], self::said($same));
        $this->assertLessThan(5, microtime(true) - $at);
        $of = fn (string $v) => Falls::of(['kind' => 'other', 'subject' => null, 'lines' => [['line' => 'asset_cash', 'company' => 'أ', 'debit' => $v, 'credit' => '0'], ['line' => 'equity', 'company' => 'ب', 'debit' => '0', 'credit' => $v]]], new GroupLines());
        foreach (['0.001', '999999999999999.999'] as $v) $this->assertSame($v, (string) $of($v)['أ']['worth']);
    }
}
