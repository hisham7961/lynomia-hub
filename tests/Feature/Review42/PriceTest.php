<?php

namespace Tests\Feature\Review42;

use App\Models\Strategy\CompetitorItem;
use App\Support\Insights\Strategy\Market\PriceAhead;
use App\Support\Insights\Strategy\Market\RivalAnswers;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Market\RivalDesk;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Strategy\MarketFixture;
use Tests\TestCase;

/** مراجعةُ الدفعة 42: السعرُ المتوقَّع والردّ */
class PriceTest extends TestCase
{
    use MarketFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMarket();
    }

    private function priced(array $of, array $x = []): CompetitorItem
    {
        $i = $this->item(['amount' => '', 'currency' => null, 'seen_on' => null, 'price_url' => null, 'name' => 'ص' . CompetitorItem::count()]);
        foreach ($of as $m => $amount) $this->saw($i, strlen($m) === 7 ? $m . '-20' : $m, (string) $amount, $x);

        return $i->refresh();
    }

    private function saw(CompetitorItem $i, string $day, string $amount, array $x = []): void
    {
        RivalDesk::price($this->rep, $i, $x + ['amount' => $amount, 'currency' => 'KWD', 'seen_on' => $day, 'price_url' => 'https://rival.example.test/p?d=' . $day . $amount]);
    }

    private function ahead(CompetitorItem $i): array
    {
        return PriceAhead::of($i->refresh()->prices, today()->toDateString());
    }

    private function months(array $a): array
    {
        return array_map(fn ($m) => [$m['month'], $m['value']->toString(), $m['low']->toString(), $m['high']->toString(), $m['tries']], $a['months']);
    }

    /** باليد: 10 12 14 16 18 30. الخطُّ (k=3..5): يخطئ 0، 0، ثم 30-20=10 ⇒ متوسطُه 3.33. الأخير: 2، 2، 12 ⇒ 5.33. الخطُّ على الستة عند 7: ميلُه 60/17.5=3.4286 ووسطُه 16.667 ⇒ 28.667 */
    public function test_by_hand_the_line_and_its_widest_miss(): void
    {
        $a = $this->ahead($this->priced(['2026-01' => 10, '2026-02' => 12, '2026-03' => 14, '2026-04' => 16, '2026-05' => 18, '2026-06' => 30]));
        $this->assertSame([['2026-07', '28.667', '18.667', '38.667', 3]], $this->months($a));
        $this->assertStringContainsString('20.0٪', (string) $a['basis']);
    }

    public function test_a_later_price_never_enters_an_earlier_trial(): void
    {
        $of = ['2025-11' => 40, '2025-12' => 41, '2026-01' => 42, '2026-02' => 43, '2026-03' => 44, '2026-04' => 45, '2026-05' => 46, '2026-06' => 47];
        $i = $this->priced($of);
        $before = $this->months(PriceAhead::of($i->prices, '2026-07-02'));
        // ما رُئي بعد يوم السؤال لا يُقرأ حين يُسأل عنه بيومٍ أسبق: مدخلُه كلُّ الأسعار
        $this->travelTo('2026-08-02 09:00');
        $this->saw($i, '2026-07-25', '47');
        $a = $this->ahead($i);
        $this->assertSame('2026-08', $a['months'][0]['month']);
        $this->assertSame('48.000', $before[0][1]);
    }

    public function test_six_months_in_two_currencies_or_taxes_are_not_six(): void
    {
        $i = $this->priced(['2026-01' => 10, '2026-02' => 11, '2026-03' => 12]);
        foreach (['2026-04' => 40, '2026-05' => 41, '2026-06' => 42] as $m => $v) $this->saw($i, $m . '-20', (string) $v, ['currency' => 'USD']);
        $this->assertSame('short', $this->ahead($i)['state']);
        $j = $this->priced(['2026-01' => 10, '2026-02' => 11, '2026-03' => 12]);
        foreach (['2026-04' => 13, '2026-05' => 14, '2026-06' => 15] as $m => $v) $this->saw($j, $m . '-20', (string) $v, ['tax' => 'included']);
        $this->assertSame('short', $this->ahead($j)['state']);
    }

    /** اشتراكٌ كان شهريّاً وصار سنويّاً: الأسعارُ القديمةُ لمدّةٍ أخرى */
    public function test_a_change_of_period_does_not_join_two_prices_into_one_line(): void
    {
        $i = $this->priced(['2025-09' => 10, '2025-10' => 10, '2025-11' => 10, '2025-12' => 10, '2026-01' => 10, '2026-02' => 10, '2026-03' => 10, '2026-04' => 10]);
        $i->update(['period' => 'month']);
        RivalDesk::edit($this->rep, $i, ['period' => 'quarter']);
        $this->saw($i, '2026-05-20', '27');
        $this->saw($i, '2026-06-20', '27');
        $this->assertNotSame('ok', $this->ahead($i)['state'], json_encode($this->months($this->ahead($i))));
    }

    /** 10 7 7 7 7 20 20 20: «آخرُ سعر» لبعد ثلاثة أشهرٍ جُرّب ثلاثاً (7 عن 20 كلَّ مرة) فأخطأ 13، أي 106٪ من وسط السعر 12.25. والصفحةُ تقول خطؤه 21.2٪ */
    public function test_no_month_is_said_whose_own_trials_missed_by_more_than_a_quarter(): void
    {
        $a = $this->ahead($this->priced(['2025-11' => 10, '2025-12' => 7, '2026-01' => 7, '2026-02' => 7, '2026-03' => 7, '2026-04' => 20, '2026-05' => 20, '2026-06' => 20]));
        $this->assertNotContains('2026-09', array_column($a['months'], 'month'), $a['basis'] . json_encode($this->months($a)));
    }

    /** سعرٌ أُعلن في أغسطس ويبدأ في أكتوبر ليس ما كان في أغسطس */
    public function test_an_announced_price_is_not_what_was_seen_that_month(): void
    {
        $i = $this->priced(['2025-11' => 40, '2025-12' => 41, '2026-01' => 42, '2026-02' => 43, '2026-03' => 44, '2026-04' => 45, '2026-05' => 46, '2026-06' => 47]);
        $row = RivalBook::items($this->rep, (string) $this->co->id, null, $i->id)['rows'][0];
        RivalAnswers::choose($this->rep, $i, ['answer' => 'watch', 'why' => 'س', 'look_on' => '2026-08-05', 'read' => RivalAnswers::print($row)]);
        $this->travelTo('2026-08-03 09:00');
        $this->saw($i, '2026-07-20', '48');
        $this->saw($i, '2026-07-28', '60', ['starts_on' => '2026-10-01']);
        $row = RivalBook::items($this->rep, (string) $this->co->id, null, $i->id)['rows'][0];
        $c = RivalAnswers::of($this->rep, [$row])[$i->id][0]['came'][0];
        $this->assertSame(['48.000', true], [$c['seen']->toString(), $c['within']]);
    }

    public function test_the_alert_goes_with_todays_right_and_says_no_price(): void
    {
        $i = $this->priced(['2026-05' => 83, '2026-06' => 83]);
        $row = RivalBook::items($this->rep, (string) $this->co->id, null, $i->id)['rows'][0];
        RivalAnswers::choose($this->rep, $i, ['answer' => 'watch', 'why' => 'خفضوا إلى 83', 'look_on' => '2026-08-05', 'read' => RivalAnswers::print($row)]);
        $this->travelTo('2026-08-06 09:00');
        $this->rep->role->update(['field_rules' => ['competitors' => ['priceFrom' => 'hide']]]);
        $this->artisan('hub:strategy-watch')->assertSuccessful();
        $all = json_encode([DB::table('alert_instances')->where('dedup_key', 'like', 'market:answer:%')->get(), DB::table('notifications_hub')->where('user_id', $this->rep->id)->get()], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('83', preg_replace('/"(?:id|[a-z_]*_id|[a-z_]*_at|subject|dedup_key|link|context)":"[^"]*"/', '', $all));
        $this->assertSame(0, DB::table('notifications_hub')->where('user_id', $this->rep->id)->where('text', 'like', '%حان أن تعود%')->count());
    }
}
