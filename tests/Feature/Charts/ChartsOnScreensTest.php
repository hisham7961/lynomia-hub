<?php

namespace Tests\Feature\Charts;

use App\Models\Quote;
use App\Models\User;
use App\Support\Finance\SalesBoard;
use App\Support\Metrics\Books\Kinds\GivenKinds;
use App\Support\Metrics\Commerce\OrderMargins;
use App\Support\Metrics\DateRange;
use App\Support\Platform\CompanyFeatures;
use App\Support\Reports\Charts\Funnel;
use App\Support\Reports\Charts\Points;
use App\Support\Reports\Charts\SideBySide;
use App\Support\Reports\Charts\Tiles;
use Brick\Math\BigDecimal;
use Tests\Feature\Books\BooksCase;

/** F-012: القُمعُ والبلاطُ والنقاطُ والرسومُ الصغيرة، كلٌّ على شاشته. والمحجوبُ لا يُقرأ من طولٍ ولا علامةٍ ولا ما يظهر عند المرور */
class ChartsOnScreensTest extends BooksCase
{
    private const SEES = ['fin' => ['v' => 1], 'plans' => ['v' => 1]];

    private function sold(array $rows): void
    {
        CompanyFeatures::set($this->owner, OrderMargins::FEATURE, $this->co->id, true, 'تجربة');
        foreach ($rows as [$id, $name, $sum, $cost]) {
            $this->product($id, $name);
            $this->order('2026-05-10', [[$id, $sum, ['quantity' => '1', 'unit_cost' => $cost]]]);
        }
    }

    private function margins(User $u): string
    {
        return (string) $this->actingAs($u)->get("/pricing?view=orders&company={$this->co->id}&period=last_month")->getContent();
    }

    // ── القُمع ──

    public function test_a_funnel_counts_who_came_as_far_not_who_stands_there(): void
    {
        foreach ([['مسودة', null, null], ['مُرسل', '2026-06-01', null], ['مرفوض', null, null], ['منتهي', '2026-06-01', null], ['ملغى', null, null], ['مقبول', '2026-06-01', null], ['محوّل', null, 'p1']] as [$state, $sent, $project]) {
            Quote::create(['total' => 100, 'currency' => 'KWD', 'status' => $state, 'sent_at' => $sent, 'meta' => $project ? ['project_id' => $project] : []]);
        }
        $this->actingAs($this->owner);
        $this->assertSame([7, 5, 2, 1], array_column(SalesBoard::data()['reach'], 'value'));
        $s = Funnel::of(SalesBoard::data()['reach']);
        $this->assertSame([null, 71, 40, 50], array_column($s, 'onward'));
        $this->assertSame([100.0, 71.4, 28.6, 14.3], array_column($s, 'width'));
        $this->get('/sales?fresh=1')->assertOk()->assertSee('كم عرضاً بلغ كلَّ خطوة؟')->assertSee('40٪ ممّا قبلها')->assertSee('أين تقف الآن');
    }

    public function test_a_funnel_that_widens_or_starts_at_nothing_is_not_drawn_and_the_unknown_has_no_width(): void
    {
        $s = fn (?int ...$v) => array_map(fn (?int $x) => ['key' => 'k', 'name' => 'n', 'value' => $x], $v);
        $this->assertNull(Funnel::of($s(0, 0)));
        $this->assertNull(Funnel::of($s(5, 6)));
        $this->assertNull(Funnel::of($s(9, 5, null, 6)));
        $f = Funnel::of($s(9, null, 4));
        $this->assertSame([[100.0, null], [null, null], [44.4, null]], array_map(fn ($x) => [$x['width'], $x['onward']], $f));
        $this->assertSame(99, Funnel::of($s(1000, 999))[1]['onward'], 'لم يمضِ الكلّ');
        $this->assertSame(1, Funnel::of($s(1000, 1))[1]['onward']);
    }

    public function test_the_funnel_says_nothing_of_a_hidden_state_or_a_hidden_amount(): void
    {
        foreach (range(1, 4) as $i) Quote::create(['total' => 876543.21, 'currency' => 'KWD', 'status' => $i > 2 ? 'مقبول' : 'مُرسل']);
        $see = ['quotes' => ['v' => 1]];
        $hide = fn (string $f) => $this->reader([], $see, ['flags' => ['monitor' => 1], 'field_rules' => ['quotes' => [$f => 'hide']]]);
        $noState = $this->actingAs($hide('status'))->get('/sales?fresh=1')->assertOk()->getContent();
        $this->assertStringNotContainsString('ch-funnel', $noState);
        $noMoney = $this->actingAs($hide('total'))->get('/sales?fresh=1')->assertOk()->assertSee('كم عرضاً بلغ')->getContent();
        $this->assertMaskedValueAbsent($noMoney, '876,543');
        $this->assertMaskedValueAbsent($noMoney, '3,506,172');
    }

    // ── البلاط ──

    public function test_tiles_fill_the_field_by_share_and_name_what_has_no_area(): void
    {
        $items = array_map(fn (int $v, int $i) => ['key' => "k{$i}", 'label' => "حساب {$i}", 'value' => "{$v}.000", 'open' => null], [600, 300, 100, -40, 0], array_keys([600, 300, 100, -40, 0]));
        $t = Tiles::of($items);
        $this->assertSame(['60.0', '30.0', '10.0'], array_column($t['tiles'], 'share'));
        $this->assertSame(['k3'], array_column($t['left'], 'key'));
        $this->assertSame('1000.000', $t['total']);
        foreach (['wide', 'slim'] as $k) {
            $this->assertEqualsWithDelta(10000, array_sum(array_map(fn ($x) => $x[$k]['w'] * $x[$k]['h'], $t['tiles'])), 5);
            foreach ($t['tiles'] as $x) {
                $this->assertEqualsWithDelta((float) $x['share'] * 100, $x[$k]['w'] * $x[$k]['h'], 5, 'المساحةُ بقدر الحصّة');
                $this->assertLessThanOrEqual(100.05, $x[$k]['x'] + $x[$k]['w']);
                $this->assertLessThanOrEqual(100.05, $x[$k]['y'] + $x[$k]['h']);
            }
        }
        $this->assertNull(Tiles::of(array_slice($items, 0, 1)));
        $many = Tiles::of(array_map(fn (int $i) => ['key' => "k{$i}", 'label' => "ح{$i}", 'value' => '1.5', 'open' => null], range(1, 40)));
        $this->assertCount(Tiles::SHOWN + 1, $many['tiles']);
        $this->assertSame(['غير ذلك (26)', '39.0', true], [end($many['tiles'])['label'], end($many['tiles'])['value'], end($many['tiles'])['rest']]);
        $this->assertSame('60.0', $many['total'], 'لا يسقط من المجموع شيء');
    }

    public function test_the_expense_tiles_are_the_lines_of_the_sheet_and_only_there(): void
    {
        $this->story();
        $this->account(61, '6100', 'رواتب', 'expense');
        $this->entry('2026-05-21', [[61, '450.500', '0'], [10, '0', '450.500']]);
        $u = $this->reader([$this->co->id], self::booksMatrix(true, true));
        $url = "/company-books/statement/expense_kinds?company={$this->co->id}&period=last_month";
        $this->actingAs($u)->get($url)->assertNotFound();
        CompanyFeatures::set($this->owner, GivenKinds::FEATURE, $this->co->id, true, 'تجربة');
        $this->actingAs($u)->get($url)->assertOk()->assertSee('أيُّ الحسابات أخذ أكثرَ المصروف؟')->assertSee('رواتب: 450.500 د.ك، 75.0٪')->assertSee('إيجار: 150.000 د.ك، 25.0٪');
        $this->actingAs($u)->get(str_replace('expense_kinds', 'profit', $url))->assertOk()->assertDontSee('ch-tiles', false);
        $other = $this->company('شركة باء');
        $this->actingAs($this->reader([$other->id], self::booksMatrix(true, true)))->get($url)->assertNotFound();
        $this->actingAs($this->reader([$this->co->id], ['fin' => ['v' => 1]]))->get($url)->assertForbidden();
    }

    // ── النقاط ──

    public function test_points_put_volume_against_margin_and_name_what_they_cannot_place(): void
    {
        $this->sold([[1, 'كثيرٌ قليلُ الهامش', '1000', '950'], [2, 'رابح', '200', '80'], [3, 'خاسر', '50', '60'], [4, 'بلا تكلفة', '777.125', null], [5, 'خسارةٌ فادحة', '10', '45']]);
        $page = $this->margins($this->reader([$this->co->id], self::SEES));
        $this->assertStringContainsString('أيُّ صنفٍ يُباع كثيراً ويبقى منه قليل؟', $page);
        $this->assertStringContainsString('كثيرٌ قليلُ الهامش: مبيعُه 1,000.000 د.ك، وبقي منه 50.000 (5.0%)', $page);
        $this->assertStringContainsString('ليس في الرسم لأن في بنوده ما لا تكلفةَ له: بلا تكلفة', $page);
        $this->assertStringContainsString('خسارةٌ فادحة (-350.0%)', $page);
        $this->assertSame(1, substr_count($page, 'class="loss" href'));
    }

    public function test_a_product_that_lost_is_not_silenced_by_the_cap(): void
    {
        $rows = array_map(fn (int $i) => [$i, "صنف {$i}", (string) (1000 + $i), '500'], range(1, OrderMargins::PRODUCTS + 3));
        $this->sold([...$rows, [900, 'صغيرٌ يخسر', '5', '9']]);
        $u = $this->reader([$this->co->id], self::SEES);
        $p = OrderMargins::products($u, $this->co->id, OrderMargins::read($u, $this->co->id, DateRange::of('2026-05-01', '2026-05-31')));
        $this->assertSame([OrderMargins::PRODUCTS + 1, 3, 'صغيرٌ يخسر'], [count($p['items']), $p['more'], end($p['items'])['name']]);
    }

    public function test_the_products_add_up_to_the_orders_and_keep_to_one_currency(): void
    {
        $this->sold([[1, 'أ', '100.125', '40.100'], [2, 'ب', '70', '20']]);
        $this->order('2026-05-11', [[1, '9999', ['quantity' => '1', 'unit_cost' => '1']]], ['currency_code' => 'USD']);
        $u = $this->reader([$this->co->id], self::SEES);
        $a = OrderMargins::read($u, $this->co->id, DateRange::of('2026-05-01', '2026-05-31'));
        $sum = array_reduce(OrderMargins::products($u, $this->co->id, $a)['items'], fn (BigDecimal $c, array $x) => $c->plus($x['margin']), BigDecimal::zero());
        $this->assertSame($a['sums'][0]['margin'], (string) $sum);
        $this->assertSame('110.025', (string) $sum);
    }

    public function test_the_margin_picture_is_for_who_sees_the_cost_of_this_company(): void
    {
        $this->sold([[1, 'أ', '100', '40'], [2, 'ب', '70', '20'], [3, 'ج', '30', '10']]);
        $boss = $this->reader([$this->co->id], self::SEES);
        $read = OrderMargins::read($boss, $this->co->id, DateRange::of('2026-05-01', '2026-05-31'));
        $this->assertStringContainsString('ch-points', $this->margins($boss));
        $hidden = $this->reader([$this->co->id], self::SEES, ['field_rules' => ['plans' => ['unitCost' => 'hide']]]);
        $far = $this->reader([$this->company('شركة باء')->id], self::SEES);
        // ولو وصله ناتجُ غيره: القراءةُ تسأل عن حقّه هو
        foreach ([$hidden, $far, $this->reader([$this->co->id], ['fin' => ['v' => 1]])] as $u) {
            $this->assertNull(OrderMargins::products($u, $this->co->id, $read));
            $this->assertStringNotContainsString('ch-points', $this->margins($u));
        }
        CompanyFeatures::set($this->owner, OrderMargins::FEATURE, $this->co->id, false, 'تجربة');
        $this->assertNull(OrderMargins::products($boss, $this->co->id, $read));
    }

    public function test_two_points_are_a_sentence_not_a_picture_and_zero_is_on_the_axis(): void
    {
        $x = fn (string $r, ?string $p) => ['key' => $r, 'name' => $r, 'revenue' => $r, 'pct' => $p, 'margin' => $p, 'loss' => $p !== null && $p < 0];
        $this->assertNull(Points::of([$x('5', '1'), $x('6', '2'), $x('7', null)]));
        $c = Points::of([$x('300', '10'), $x('200', '20'), $x('100', '-10')]);
        $this->assertSame([33.33, 0.0, 100.0], array_column($c['marks'], 'y'));
        $this->assertSame([100.0, 66.67, 33.33], array_column($c['marks'], 'x'));
        $this->assertSame(66.67, $c['zero']);
    }

    // ── جنباً إلى جنب ──

    public function test_side_by_side_shares_a_scale_within_a_currency_and_a_week_with_an_unknown_day_is_unknown(): void
    {
        $days = function (string $v, ?string $gap = null): array {
            $out = [];
            for ($d = strtotime('2026-06-01 UTC'); $d <= strtotime('2026-06-14 UTC'); $d += 86400) $out[date('Y-m-d', $d)] = date('Y-m-d', $d) === $gap ? null : BigDecimal::of($v);

            return $out;
        };
        $of = fn (string $k, string $cur, array $days) => ['key' => $k, 'name' => $k, 'days' => $days, 'from' => '2026-06-01', 'to' => '2026-06-15', 'currency' => $cur];
        $c = SideBySide::of([$of('أ', 'KWD', $days('10')), $of('ب', 'KWD', $days('5', '2026-06-03')), $of('ج', 'USD', $days('1000'))]);
        $this->assertSame([['from' => '2026-06-01', 'to' => '2026-06-07'], ['from' => '2026-06-08', 'to' => '2026-06-14']], $c['weeks'], 'يومُ أمسٍ لم يصل لأحد');
        $this->assertSame(['KWD', 'USD'], array_column($c['sets'], 'currency'));
        $this->assertSame([[['value' => '70.000', 'tall' => '100.0'], ['value' => '70.000', 'tall' => '100.0']], [['value' => null, 'tall' => null], ['value' => '35.000', 'tall' => '50.0']]], array_column($c['sets'][0]['items'], 'bars'));
        $this->assertSame('100.0', $c['sets'][1]['items'][0]['bars'][0]['tall'], 'عملةٌ أخرى بمقياسها');
        $this->assertNull(SideBySide::of([$of('أ', 'KWD', $days('10'))]));
        $this->assertNull(SideBySide::of([$of('أ', 'KWD', []), $of('ب', 'KWD', [])]));
    }

    public function test_the_companies_stand_side_by_side_on_the_decision_sheet_and_not_when_one_is_chosen(): void
    {
        $b = $this->company('شركة باء');
        $s = $this->source($b, 'KWD');
        $this->synced($s, '2026-06-15 06:00:00');
        $this->synced($this->src, '2026-06-15 06:00:00');
        $this->order('2026-06-12', [[1, '70.250']]);
        $this->order('2026-06-12', [[1, '35.125']], [], $s);
        $page = $this->actingAs($this->owner)->get('/ceo')->assertOk()->assertSee('أيُّ شركةٍ تصعد وأيُّها تهبط؟')->assertSee('70.250')->assertSee('35.125')->getContent();
        $this->assertStringContainsString('--h:50.0%', $page);
        CompanyFeatures::set($this->owner, \App\Support\Sources\MirrorScope::FEATURE, $b->id, false, 'تجربة');
        $this->actingAs($this->owner)->get('/ceo')->assertOk()->assertDontSee('أيُّ شركةٍ تصعد')->assertDontSee('35.125');
        $this->actingAs($this->reader([$b->id], self::SEES))->get('/ceo')->assertForbidden();
    }
}
