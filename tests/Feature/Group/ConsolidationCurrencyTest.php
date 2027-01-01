<?php

namespace Tests\Feature\Group;

use App\Support\Group\GroupRates;
use App\Support\Money\MissingExchangeRateException;
use Brick\Math\BigDecimal;
use Tests\TestCase;

/** B-044: المصنعُ بالدولار. السعرُ المسجَّلُ وحدَه، وما غاب منه يوقف الرقمَ باسمه */
class ConsolidationCurrencyTest extends TestCase
{
    use ConsolidationFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootBooks('USD');
    }

    public function test_a_missing_rate_stops_the_figures_and_is_named(): void
    {
        $this->ready($this->owner);
        $this->assertSame(['لا سعرَ مسجَّلاً من USD إلى KWD ليوم 2026-06-30 ولا في الشهر الذي قبله'], self::why($this->built()));
        $this->rate('USD', 'KWD', '0.300', '2026-06-20');   // وللمتوسّط أيّامٌ قبله بلا سعر
        $this->assertSame(['لا سعرَ مسجَّلاً من USD إلى KWD ليوم 2026-06-01 ولا في الشهر الذي قبله'], self::why($this->built()));
        $this->rate('USD', 'KWD', '0.310', '2026-05-31');
        $this->assertSame(['لا سعرَ مسجَّلاً من USD إلى KWD ليوم 2026-01-01 ولا في الشهر الذي قبله'], self::why($this->built()));
        foreach ($this->built()['lines'] as $l) $this->assertNull($l['total']);
        $this->rate('USD', 'KWD', '0.320', '2026-01-01');
        $this->assertSame([], self::why($this->built()));
    }

    public function test_the_translation_difference_is_the_balance_times_the_change_in_rate(): void
    {
        foreach ([['0.320', '2026-01-01'], ['0.310', '2026-05-31'], ['0.300', '2026-06-20']] as [$r, $d]) $this->rate('USD', 'KWD', $r, $d);
        $this->ready($this->owner);
        $c = $this->built();
        $sub = collect($c['members'])->firstWhere('company', (string) $this->sub->id);
        // ١٩ يوماً بـ0.310 و١١ بـ0.300
        $this->assertSame(['0.3', '0.306333333333', '0.32'], [$sub['rates']['closing'], $sub['rates']['flow'], $sub['rates']['equity']]);
        $of = collect($c['lines'])->mapWithKeys(fn ($l) => [$l['key'] => $l['cells'][(string) $this->sub->id] ?? null])->filter()->all();
        // نقد 700×0.3، ذمم −100×0.3، رأس مال −500×0.32، إيراد −250×م، مصروف 150×م
        $this->assertSame(['210.000', '-30.000', '-160.000', '-76.583', '45.950'], [$of['asset_cash'], $of['liability_payable'], $of['equity'], $of['income'], $of['expense']]);
        // الفرق: −500×(0.3−0.32) − 100×(0.3−م) = 10 + 0.633333
        $this->assertSame('10.633', $of['translation']);
        $this->assertArrayNotHasKey('rounding', $of);
        $sum = array_reduce($of, fn (BigDecimal $s, string $v) => $s->plus($v), BigDecimal::zero());
        $this->assertTrue($sum->isZero());
        $b = self::totals($c, 'balance');
        $this->assertSame($b['مجموعُ الأصول'], $b['مجموعُ الالتزامات وحقوق الملكيّة']);
        // المتّفقُ عليه أقلُّهما بعملة المجموعة: 100 دولار = 30
        $this->assertSame(['30.000', '90.000'], [$c['matches'][0]['agreed'], $c['matches'][0]['left']]);
    }

    public function test_what_rounding_leaves_is_a_line_of_its_own(): void
    {
        foreach (['2026-01-01', '2026-05-31', '2026-06-20'] as $d) $this->rate('USD', 'KWD', '0.3333', $d);
        $this->entry('2026-06-21', [[1, '0.01', '0'], [2, '0.01', '0'], [7, '0.01', '0'], [4, '0', '0.03']], ['currency_code' => 'USD'], $this->by);
        $this->ready($this->owner);
        $c = $this->built();
        $this->assertSame([], self::why($c));
        foreach ($c['lines'] as $l) if ($l['key'] === 'rounding') $round = $l['total'];
        $this->assertSame('0.001', ltrim($round ?? 'لا سطر', '-'));
        $b = self::totals($c, 'balance');
        $this->assertSame($b['مجموعُ الأصول'], $b['مجموعُ الالتزامات وحقوق الملكيّة']);
    }

    public function test_an_average_needs_every_day(): void
    {
        $this->rate('USD', 'KWD', '0.300', '2026-03-01');
        $rates = new GroupRates();
        $this->assertSame('0.3', (string) $rates->average('USD', 'KWD', '2026-03-01', '2026-04-01')->strippedOfTrailingZeros());
        $this->expectException(MissingExchangeRateException::class);
        $rates->average('USD', 'KWD', '2026-03-01', '2026-04-02');   // مضى عليه ٣٢ يوماً
    }
}
