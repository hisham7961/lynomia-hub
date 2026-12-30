<?php

namespace Tests\Feature\Metrics;

use App\Support\Finance\Currency;
use App\Support\Money\CurrencyCode;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\MissingExchangeRateException;
use App\Support\Money\MixedCurrencyException;
use App\Support\Money\Money;
use App\Support\Money\MoneySum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** الأرقامُ المتوقَّعة من اختبارات premier-dash bcbd06372: tests/Unit/Money/{MoneyTest,CurrencyConverterTest}.php */
class MoneyTest extends TestCase
{
    private function rate(string $from, string $to, string $rate, string $day, ?string $id = null): void
    {
        DB::table('currency_rates')->insert(['id' => $id ?? (string) Str::uuid(), 'from_cur' => $from, 'to_cur' => $to, 'rate' => $rate, 'as_of' => $day, 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
    }

    private function converter(): CurrencyConverter
    {
        return new CurrencyConverter(new HubExchangeRates());
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    public function test_exact_arithmetic_and_display_rounding(): void
    {
        $this->assertSame('0.300', Money::of('0.1', 'KWD')->plus(Money::of('0.2', 'KWD'))->toString());
        $t = Money::zero('KWD');
        for ($i = 0; $i < 1000; $i++) $t = $t->plus(Money::of('0.001', 'KWD'));
        $this->assertSame('1.000', $t->toString());
        $this->assertSame(['1.235', '1.23', '0.126', '-0.126'], [Money::of('1.2345', 'KWD')->toString(), Money::of('1.2345', 'USD')->toString(),
            Money::of('0.1255', 'KWD')->toString(), Money::of('-0.1255', 'KWD')->toString()]);
        $this->assertSame('0.004', Money::of('0.0014', 'KWD')->plus(Money::of('0.0014', 'KWD'))->plus(Money::of('0.0014', 'KWD'))->toString());
        $this->assertSame('-150.500', Money::of('100.000', 'KWD')->minus(Money::of('250.500', 'KWD'))->toString());
        $this->assertSame(['1,234,567.890', '−1,234.50', '+12.000', '0.000'], [Money::of('1234567.89', 'KWD')->forHumans(), Money::of('-1234.5', 'USD')->forHumans(),
            Money::of('12', 'KWD')->forHumans(true), Money::of('-0.0001', 'KWD')->forHumans(true)]);
    }

    public function test_float_and_unknown_currency_are_refused_and_currencies_never_mix(): void
    {
        foreach ([fn () => Money::of(10.25, 'KWD'), fn () => Money::of('100', 'KUWAIT'), fn () => Money::of('1', 'ريال'), fn () => Money::of('x', 'KWD')] as $bad) {
            try {
                $bad();
                $this->fail('قُبل ما يجب رفضُه');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(MixedCurrencyException::class);
        Money::zero('KWD')->plus(Money::zero('USD'));
    }

    public function test_hub_spellings_of_one_currency_are_one(): void
    {
        $this->assertSame(['KWD', 'KWD', 'USD', 'AED', 'EUR', null, null], array_map(CurrencyCode::iso(...), ['د.ك', 'kwd', 'دولار', 'درهم', 'يورو', 'ريال', '']));
        $this->assertSame([3, 2, 0], array_map(CurrencyCode::decimals(...), ['KWD', 'USD', 'JPY']));
        $this->assertSame('3.000', Money::of('1', 'د.ك')->plus(Money::of('2', 'KWD'))->toString());
    }

    public function test_a_missing_rate_is_never_one(): void
    {
        $this->expectException(MissingExchangeRateException::class);
        $this->converter()->convert(Money::of('100000', 'SAR'), 'KWD', '2026-06-15');
    }

    /** الأرقامُ نفسُها في Premier: ٨ ريالات للدينار ثم ١٠؛ وسعرُ Hub معكوسُ الاتجاه فيُسجَّل KWD→SAR */
    public function test_the_day_rate_applies_and_an_inverse_pair_is_read(): void
    {
        $this->rate('د.ك', 'SAR', '8', '2026-06-01');
        $this->rate('KWD', 'SAR', '10', '2026-07-01');
        $c = $this->converter();
        $this->assertSame('100.000', $c->convert(Money::of('800', 'SAR'), 'KWD', '2026-06-01')->toString());
        $this->assertSame('80.000', $c->convert(Money::of('800', 'SAR'), 'KWD', '2026-07-01')->toString());
        $this->assertSame('800.00', $c->convert(Money::of('100', 'KWD'), 'SAR', '2026-06-15')->toString());
        $this->assertSame([0, 14, null], [$c->ageDays('SAR', 'KWD', '2026-06-01'), $c->ageDays('SAR', 'KWD', '2026-06-15'), $c->ageDays('KWD', 'KWD', '2026-06-15')]);
        $this->assertSame('1234.567', $c->convert(Money::of('1234.567', 'KWD'), 'KWD', '2020-01-01')->toString());
        $this->assertTrue($c->convert(Money::zero('AED'), 'KWD', '2026-06-15')->isZero());
    }

    public function test_thirty_one_days_is_the_last_day_a_rate_is_good(): void
    {
        $this->rate('دولار', 'د.ك', '0.3070000000', '2026-06-01');
        $c = $this->converter();
        $this->assertSame('30.700', $c->convert(Money::of('100', 'USD'), 'KWD', '2026-07-02')->toString());
        $this->assertSame(31, $c->ageDays('USD', 'KWD', '2026-07-02'));
        foreach (['2026-07-03', '2026-05-31'] as $day) {
            try {
                $c->convert(Money::of('100', 'USD'), 'KWD', $day);
                $this->fail("حُوِّل بلا سعرٍ صالح في {$day}");
            } catch (MissingExchangeRateException $e) {
                $this->assertSame($day, $e->onDay);
            }
        }
    }

    public function test_iso_spelling_wins_when_one_day_has_two_and_no_third_currency_is_bridged(): void
    {
        $this->rate('EUR', 'USD', '1.1', '2026-06-01');
        // المعرّفُ عشوائيّ، فالحكمُ لا يتبعه: الترتيبان معاً
        [$low, $high] = ['00000000-0000-4000-8000-000000000001', 'ffffffff-0000-4000-8000-000000000001'];
        foreach ([[$low, $high], [$high, $low]] as [$plain, $iso]) {
            DB::table('currency_rates')->whereIn('id', [$low, $high])->delete();
            $this->rate('دولار', 'د.ك', '0.9', '2026-06-01', $plain);
            $this->rate('USD', 'KWD', '0.3', '2026-06-01', $iso);
            $c = $this->converter();
            $this->assertSame('30.000', $c->convert(Money::of('100', 'USD'), 'KWD', '2026-06-01')->toString());
        }
        $this->assertNull($c->ageDays('EUR', 'KWD', '2026-06-01'));
    }

    public function test_a_sum_is_whole_or_says_what_is_missing(): void
    {
        $this->rate('USD', 'KWD', '0.307', '2026-06-01');
        $s = (new MoneySum('KWD', $this->converter()))->add('10', 'KWD', '2026-06-05')->add('100', 'USD', '2026-06-11');
        $this->assertTrue($s->isComplete());
        $this->assertSame(['40.700', true, 10], [$s->total()->toString(), $s->hasConversions(), $s->oldestRateAgeDays()]);
        $s->add('5', 'EUR', '2026-06-12')->add('0', 'AED', '2026-06-12')->add('5', 'EUR', '2026-06-13');
        $this->assertFalse($s->isComplete());
        $this->assertSame('سعرُ الصرف إلى KWD ناقص: EUR. عددُ الأيّام: 2، بين 2026-06-12 و2026-06-13', $s->missingInWords());
    }
}
