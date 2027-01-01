<?php

namespace Tests\Feature\Review37;

use App\Models\User;
use App\Support\Metrics\Commerce\OrderMargins;
use App\Support\Metrics\DateRange;
use App\Support\Platform\CompanyFeatures;
use App\Support\Reports\Charts\Funnel;
use App\Support\Reports\Charts\Points;
use App\Support\Reports\Charts\Tiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Books\BooksCase;

/** مراجعةُ الدفعة ٣٧ — ما تقوله الرسومُ عن أرقامها */
class ChartsTellTheTruthTest extends BooksCase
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

    private function page(User $u): string
    {
        return (string) $this->actingAs($u)->get("/pricing?view=orders&company={$this->co->id}&period=last_month")->assertOk()->getContent();
    }

    public function test_a_product_sold_just_below_its_cost_is_marked_as_sold_below_its_cost(): void
    {
        $this->sold([[1, 'خاسرٌ بقليل', '10000', '10004'], [2, 'ب', '200', '80'], [3, 'ج', '50', '30']]);
        $u = $this->reader([$this->co->id], self::SEES);
        $read = OrderMargins::read($u, $this->co->id, DateRange::of('2026-05-01', '2026-05-31'));
        $this->assertSame(1, $read['sums'][0]['losing'], 'والشاشةُ نفسُها تعدّه خاسراً');
        $marks = array_column(Points::of(OrderMargins::products($u, $this->co->id, $read)['items'])['marks'], null, 'name');
        $this->assertSame('-4.000', $marks['خاسرٌ بقليل']['margin']);
        $this->assertTrue($marks['خاسرٌ بقليل']['loss'], 'بيع بأقلَّ من تكلفته ورُسم «بقي منه»');
    }

    /** ردُّ ما بيع بربحٍ في فترةٍ سابقة: مبلغُه وتكلفتُه سالبان، وليس بيعاً بخسارة */
    public function test_a_product_only_returned_is_not_one_sold_below_its_cost(): void
    {
        $this->sold([[1, 'أ', '100', '40'], [2, 'ب', '70', '90']]);
        $this->product(3, 'رُدّ وحدَه');
        $this->order('2026-05-12', [[3, '-15', ['quantity' => '-1', 'unit_cost' => '10']]]);
        $u = $this->reader([$this->co->id], self::SEES);
        $read = OrderMargins::read($u, $this->co->id, DateRange::of('2026-05-01', '2026-05-31'));
        $items = array_column((array) OrderMargins::products($u, $this->co->id, $read)['items'], null, 'name');
        $this->assertSame([false, true, false], [$items['أ']['loss'], $items['ب']['loss'], $items['رُدّ وحدَه']['loss']]);
        $this->assertSame(['ب'], array_column(OrderMargins::losers($u, $this->co->id, $read)['items'], 'name'));
    }

    public function test_a_product_given_free_is_a_loss_not_a_missing_cost(): void
    {
        $this->sold([[1, 'أ', '100', '40'], [2, 'ب', '70', '20'], [3, 'ج', '30', '10'], [4, 'أُعطي مجّاناً', '0', '45']]);
        $page = $this->page($this->reader([$this->co->id], self::SEES));
        $this->assertStringContainsString('ch-points', $page);
        $this->assertStringNotContainsString('ليس في الرسم لأن في بنوده ما لا تكلفةَ له: أُعطي مجّاناً', $page, 'تكلفتُه معلومة: 45');
        $this->assertStringContainsString('خرج بلا مبيعٍ يُنسب إليه، وتكلفتُه معلومة: أُعطي مجّاناً (45.000', $page);
    }

    public function test_the_caption_counts_the_losers_not_drawn_and_leads_to_all_of_them(): void
    {
        $rows = array_map(fn (int $i) => [$i, "صنف {$i}", (string) (1000 + $i), '500'], range(1, OrderMargins::PRODUCTS));
        foreach (range(1, 13) as $i) $rows[] = [900 + $i, "يخسر {$i}", '5', (string) (9 + $i)];
        $this->sold($rows);
        $u = $this->reader([$this->co->id], self::SEES);
        $page = $this->page($u);
        $this->assertStringNotContainsString('يخسر 1<', $page);
        $this->assertStringContainsString('ما لم يُذكر من الأصناف: 3، منها 3 بيع بأقلَّ من تكلفته', $page);
        $this->assertSame(1, preg_match('~<a href="([^"]+)">كلُّ ما خسر</a>~u', $page, $to));
        $all = (string) $this->actingAs($u)->get(html_entity_decode($to[1]))->assertOk()->getContent();
        $list = substr($all, (int) strpos($all, 'sl-docs'));
        foreach (range(1, 13) as $i) $this->assertStringContainsString("يخسر {$i}<", $list);
        $this->assertStringNotContainsString('صنف 5<', $list, 'ليس خاسراً');
    }

    public function test_the_list_of_losers_is_closed_to_whom_the_cost_is_hidden(): void
    {
        $this->sold([[1, 'صنف سرّي', '10', '40'], [2, 'ب', '70', '20']]);
        $ask = "/pricing?view=orders&show=items&company={$this->co->id}&period=last_month";
        $this->assertStringContainsString('صنف سرّي', (string) $this->actingAs($this->reader([$this->co->id], self::SEES))->get($ask)->assertOk()->getContent());
        foreach ([['scope' => 'proj'], ['field_rules' => ['fin' => ['total' => 'hide']]], ['field_rules' => ['plans' => ['unitCost' => 'hide']]]] as $i => $role) {
            $this->assertStringNotContainsString('صنف سرّي', (string) $this->actingAs($this->reader([$this->co->id], self::SEES, $role))->get($ask)->getContent(), "قارئ {$i}");
        }
        $far = $this->reader([$this->company('أخرى')->id], self::SEES);
        $this->assertStringNotContainsString('صنف سرّي', (string) $this->actingAs($far)->get($ask)->getContent());
    }

    /** حسابٌ لم يُعرف مبلغُه: لا «مجموعَ» يُقسم على بلاطه، فلا يُرسم شيء */
    public function test_an_unknown_amount_leaves_no_tiles_of_a_wrong_total(): void
    {
        $tiles = new \ReflectionMethod(\App\Http\Controllers\Web\CompanyBooksController::class, 'tiles');
        $line = fn (string $k, ?string $v) => ['key' => $k, 'label' => $k, 'level' => 'account', 'amounts' => ['amount' => $v], 'open' => null];
        $this->assertNotNull($tiles->invoke(null, ['lines' => [$line('a', '30.000'), $line('b', '20.000')]]));
        $this->assertNull($tiles->invoke(null, ['lines' => [$line('a', '30.000'), $line('b', '20.000'), $line('c', null)]]));
    }

    public function test_a_part_is_never_all_of_it_and_a_step_reached_by_one_has_a_bar(): void
    {
        $t = Tiles::of([['key' => 'a', 'label' => 'أ', 'value' => '99990.000', 'open' => null], ['key' => 'b', 'label' => 'ب', 'value' => '30.000', 'open' => null]]);
        $this->assertGreaterThan(0.0, Funnel::of([['key' => 'a', 'name' => 'أ', 'value' => 5000], ['key' => 'b', 'name' => 'ب', 'value' => 1]])[1]['width'], 'خطوةٌ بلغها واحدٌ بلا عمود كأن أحداً لم يبلغها');
        $this->assertNotSame('100.0', $t['tiles'][0]['share']);
    }

    public function test_the_picture_costs_the_same_for_three_products_and_three_hundred(): void
    {
        $u = $this->reader([$this->co->id], self::SEES);
        $this->sold(array_map(fn (int $i) => [$i, "صنف {$i}", (string) (100 + $i), '50'], range(1, 3)));
        $n = function () use ($u): int {
            Cache::flush();
            $this->page($u);
            Cache::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->page($u);

            return count(DB::getQueryLog());
        };
        $few = $n();
        $this->sold(array_map(fn (int $i) => [$i, 'صنفٌ طويلُ الاسم جدّاً من أصناف المستودع الرئيسيّ ' . $i, (string) (100 + $i), '50'], range(10, 300)));
        $this->assertLessThanOrEqual($few + 3, $n());
    }

    public function test_one_who_sees_only_his_own_is_not_shown_the_margins(): void
    {
        $this->sold([[1, 'صنف سرّي', '100', '40'], [2, 'ب', '70', '20'], [3, 'ج', '30', '10']]);
        foreach ([[self::SEES, ['scope' => 'proj']], [self::SEES, ['field_rules' => ['fin' => ['total' => 'hide']]]], [self::SEES, ['field_rules' => ['services' => ['cost' => 'hide']]]]] as $i => [$m, $role]) {
            $html = (string) $this->actingAs($this->reader([$this->co->id], $m, $role))->get("/pricing?view=orders&company={$this->co->id}&period=last_month")->getContent();
            $this->assertStringNotContainsString('ch-points', $html, "قارئ {$i}");
            $this->assertStringNotContainsString('صنف سرّي', $html, "قارئ {$i}");
        }
    }

    public function test_the_losers_tab_shuts_with_every_other_door_and_turns_its_pages(): void
    {
        $this->sold(array_map(fn (int $i) => [$i, "يخسر {$i}", '10', (string) (20 + $i)], range(1, 60)));
        $ask = "/pricing?view=orders&show=items&company={$this->co->id}&period=last_month";
        $u = $this->reader([$this->co->id], self::SEES);
        $list = fn (string $q) => strstr((string) $this->actingAs($u)->get($q)->assertOk()->getContent(), 'sl-docs') ?: '';
        $this->assertSame([50, 10], [substr_count($list($ask), 'يخسر '), substr_count($list($ask . '&page=2'), 'يخسر ')]);
        foreach ([[self::SEES, ['field_rules' => ['services' => ['cost' => 'hide']]]], [self::SEES, ['field_rules' => ['fin' => ['amount' => 'hide']]]], [['fin' => ['v' => 1]], []], [['plans' => ['v' => 1]], []]] as $i => [$m, $role]) {
            $this->assertStringNotContainsString('يخسر ', (string) $this->actingAs($this->reader([$this->co->id], $m, $role))->get($ask)->getContent(), "قارئ {$i}");
        }
        CompanyFeatures::set($this->owner, OrderMargins::FEATURE, $this->co->id, false, 'تجربة');
        $this->assertStringNotContainsString('يخسر ', (string) $this->actingAs($u)->get($ask)->getContent());
    }

    public function test_a_loser_in_another_currency_is_listed_or_the_tab_says_it_is_not(): void
    {
        $this->sold([[1, 'رابح', '100', '40']]);
        $this->product(2, 'خاسرٌ بالدولار');
        $this->order('2026-05-11', [[2, '50', ['quantity' => '1', 'unit_cost' => '90']]], ['currency_code' => 'USD']);
        $u = $this->reader([$this->co->id], self::SEES);
        $html = (string) $this->actingAs($u)->get("/pricing?view=orders&show=items&company={$this->co->id}&period=last_month")->assertOk()->getContent();
        $end = substr($html, (int) strpos($html, 'أيُّ الأوامر'));
        $this->assertStringContainsString('خاسرٌ بالدولار', $end, trim(preg_replace('/\s+/u', ' ', strip_tags(substr($end, 0, 2500)))));
    }

    /** @return array{0: string, 1: string} الصفحةُ كلُّها، وما تحت الألسنة نصّاً */
    private function tab(string $more): array
    {
        $html = (string) $this->actingAs($this->reader([$this->co->id], self::SEES))->get("/pricing?view=orders&company={$this->co->id}&{$more}")->assertOk()->getContent();

        return [$html, trim((string) preg_replace('/\s+/u', ' ', strip_tags(substr($html, (int) strpos($html, 'أيُّ الأوامر')))))];
    }

    public function test_losers_of_two_currencies_stand_apart_each_in_its_own(): void
    {
        $this->sold([[1, 'خاسرٌ في كليهما', '10', '40'], [2, 'رابح', '100', '40']]);
        $this->order('2026-05-11', [[1, '50', ['quantity' => '1', 'unit_cost' => '90']]], ['currency_code' => 'USD']);
        [, $said] = $this->tab('show=items&period=last_month');
        $this->assertSame(2, substr_count($said, 'خاسرٌ في كليهما'));
        $this->assertMatchesRegularExpression('/−30\.000 د\.ك.*−40\.00 USD/u', $said, 'عملةُ الشركة أوّلاً، وكلٌّ بمنازله');
        $this->assertStringNotContainsString('70.', $said);
    }

    public function test_the_picture_of_one_currency_leads_to_the_others(): void
    {
        $this->sold([[1, 'أ', '100', '40'], [2, 'ب', '70', '20'], [3, 'ج', '30', '10'], [4, 'د', '1', '0.5']]);
        foreach ([1, 2, 4] as $i) $this->order('2026-05-11', [[$i, "{$i}00", ['quantity' => '1', 'unit_cost' => '90']]], ['currency_code' => 'USD']);
        [$html] = $this->tab('period=last_month');
        $this->assertStringContainsString('الرسمُ بـد.ك وحدَها', $html);
        $this->assertSame(1, preg_match('~<a href="([^"]+cur=USD)">USD \(3 أوامر\)</a>~u', $html, $to));
        $usd = (string) $this->get(html_entity_decode($to[1]))->assertOk()->getContent();
        $this->assertStringContainsString('الرسمُ بـUSD وحدَها', $usd);
        $chart = substr($usd, (int) strpos($usd, 'ch-points'), (int) strpos($usd, 'الأصناف جدولاً') - (int) strpos($usd, 'ch-points'));
        $this->assertStringContainsString('د: مبيعُه 400.00 USD', $chart);
        $this->assertStringNotContainsString('د.ك', $chart);
    }

    public function test_no_loss_is_said_of_everything_only_when_everything_was_read(): void
    {
        $this->sold([[1, 'أ', '100', '40']]);
        foreach (['loss', 'items'] as $show) $this->assertStringContainsString('بأقلَّ من تكلفته في هذه الفترة، بأيِّ عملة.', $this->tab("show={$show}&period=last_month")[1]);
        $this->order('2026-05-12', [[1, '20', ['quantity' => '1', 'unit_cost' => '0']]], ['currency_code' => 'USD']);
        $this->order('2026-05-13', [[null, '5', ['quantity' => '1', 'unit_cost' => '9']]]);
        foreach (['loss', 'items'] as $show) {
            $said = $this->tab("show={$show}&period=last_month")[1];
            $this->assertStringContainsString('أمر واحد بلا تكلفةٍ كاملة', $said);
            $this->assertStringNotContainsString('بأيِّ عملة', $said);
        }
        $this->assertStringContainsString('بند واحد بلا صنفٍ في أودو', $said);
    }

    public function test_days_not_read_are_not_days_without_a_loss(): void
    {
        $this->sold([[1, 'أ', '100', '40']]);
        $this->synced($this->src, '2026-05-20 20:59:59');
        $said = $this->tab('show=items&period=last_month')[1];
        $this->assertStringContainsString('ما بعد 2026-05-19: لم يكتمل استيرادُه.', $said);
        $this->assertStringNotContainsString('بأيِّ عملة', $said);
    }

    public function test_asking_for_another_currency_opens_no_door(): void
    {
        $this->sold([[1, 'سرٌّ بالدينار', '10', '40']]);
        foreach ([1, 2, 3] as $i) {
            if ($i > 1) $this->product($i, "سرٌّ {$i}");
            $this->order('2026-05-11', [[$i, "{$i}77", ['quantity' => '1', 'unit_cost' => '990']]], ['currency_code' => 'USD']);
        }
        foreach ([['plans' => ['unitCost' => 'hide']], ['services' => ['cost' => 'hide']], ['fin' => ['total' => 'hide']]] as $rules) foreach (['items', 'loss', 'all'] as $show) {
            $html = (string) $this->actingAs($this->reader([$this->co->id], self::SEES, ['field_rules' => $rules]))->get("/pricing?view=orders&show={$show}&cur=USD&company={$this->co->id}&period=last_month")->getContent();
            foreach (['سرٌّ', '177.00', 'ch-points'] as $said) $this->assertStringNotContainsString($said, $html);
        }
        $this->actingAs($this->reader([$this->co->id], self::SEES))->get("/pricing?view=orders&cur=XXX&company={$this->co->id}&period=last_month")->assertOk()->assertDontSee('XXX');
    }
}
