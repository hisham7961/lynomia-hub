<?php

namespace Tests\Feature\Review29;

use App\Support\Finance\Currency;
use App\Support\Finance\Rates\RateBook;
use App\Support\Money\CurrencyConverter;
use App\Support\Money\HubExchangeRates;
use App\Support\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** مراجعة 29: يومُ السعر يومٌ حقيقيّ، والسعرُ المعروضُ هو الذي يُحوَّل به */
class RatesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCore();
        $this->travelTo('2026-03-10 10:00:00');
        Currency::flush();
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    public function test_يومُ_السعر_يُحفظ_يوماً_أو_يُرفض_مهما_كُتب(): void
    {
        foreach (['yesterday', '1 March 2026', '03/01/2026'] as $day) {
            $this->actingAs($this->owner)->identityConfirmed()->from('/admin/currency-rates')->post('/admin/currency-rates', ['from_cur' => 'USD', 'to_cur' => 'KWD', 'rate' => '0.3071', 'as_of' => $day, 'source' => 'بنك الكويت المركزي'])->assertRedirect();
        }
        foreach (DB::table('currency_rates')->pluck('as_of') as $d) $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}/', (string) $d);
    }

    /** المباشرُ قديمٌ فوق ٣١ يوماً، والمقلوبُ حديث: المحوّلُ يأخذ المقلوب، والشاشةُ و«اسأل» تعرضان القديم */
    public function test_السعرُ_الذي_يُقال_إنه_يحكم_اليومَ_هو_الذي_يُحوَّل_به(): void
    {
        foreach ([['USD', 'KWD', '0.30', '2025-12-01'], ['KWD', 'USD', '4', '2026-03-05']] as [$f, $t, $r, $d]) {
            DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => $f, 'to_cur' => $t, 'rate' => $r, 'as_of' => $d, 'source' => 'نشرة', 'created_at' => now(), 'updated_at' => now()]);
        }
        Currency::flush();
        $got = (new CurrencyConverter(new HubExchangeRates()))->convert(Money::of('100', 'USD'), 'KWD', '2026-03-10')->toString();
        $said = RateBook::used('USD', 'KWD', '2026-03-10');
        $this->assertSame('25.000', $got);
        $this->assertSame(['2026-03-05', true, false], [$said['day'], $said['inverted'], $said['old']]);
    }

    public function test_وسعرٌ_أصغرُ_من_خانات_العمود_يُرفض_ولا_يُحفظ_صفراً(): void
    {
        $this->actingAs($this->owner)->identityConfirmed()->from('/admin/currency-rates')->post('/admin/currency-rates', ['from_cur' => 'USD', 'to_cur' => 'KWD', 'rate' => '0.00000000001', 'as_of' => '2026-03-01', 'source' => 'نشرة'])->assertRedirect();
        $this->assertSame(0, DB::table('currency_rates')->count());
    }

    /** الزوجُ نفسُه مقلوباً: سعران ليومٍ واحدٍ لا يجتمعان */
    public function test_وملفٌّ_يعكس_زوجاً_مسجَّلاً_ليومه_يُردّ(): void
    {
        DB::table('currency_rates')->insert(['id' => (string) Str::uuid(), 'from_cur' => 'USD', 'to_cur' => 'KWD', 'rate' => '0.3071', 'as_of' => '2026-03-01', 'source' => 'نشرة', 'created_at' => now(), 'updated_at' => now()]);
        Currency::flush();
        $r = RateBook::fromFile($this->owner, "KWD,USD,2026-03-01,4\nEUR,KWD,2026-03-01,0.35", 'نشرة');
        $this->assertSame([false, 1, 1], [$r['ok'], count($r['wrong']), DB::table('currency_rates')->count()]);
    }
}
