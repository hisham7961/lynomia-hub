<?php

namespace Tests\Feature\Reports;

use App\Support\Metrics\Books\Books;
use App\Support\Metrics\Books\Statements;
use App\Support\Metrics\DateRange;
use App\Support\Reports\Charts\MoneyCharts;
use App\Support\Reports\Charts\River;
use App\Support\Reports\Charts\Walk;
use Brick\Math\BigDecimal;

/** النهرُ والجسرُ من سطور القائمة: مجموعُهما يبلغ رقمَها، أو يُعلن الفرق */
class MoneyChartsTest extends ReportsCase
{
    /** @return array<string, array<string, mixed>> */
    private function charts(string $kind, string $from = '2026-05-01', string $to = '2026-05-31'): array
    {
        $u = $this->manager();
        $s = Statements::of(Books::for($u, $this->co->id), $kind, DateRange::of($from, $to), 'previous');

        return ['s' => $s] + array_column(MoneyCharts::of($s), null, 'key');
    }

    private static function sum(array $rows): string
    {
        return (string) array_reduce($rows, fn (BigDecimal $c, array $x) => $x['value'] === null || $x['kind'] === 'total' ? $c : $c->plus($x['value']), BigDecimal::zero());
    }

    public function test_the_river_and_the_bridge_add_up_to_the_statement(): void
    {
        $this->story();
        $c = $this->charts('profit');
        // الدخل ١٠٠٠٫٢٥٠، التكلفة ٤٠٠٫١٠٠، الإيجار ١٥٠، الباقي ٤٥٠٫١٥٠
        $this->assertSame('450.150', $c['s']['figures']['net']);
        $this->assertSame(['1000.250', '1000.250'], [self::sum($c['river']['sources']), self::sum($c['river']['branches'])]);
        $this->assertSame('450.150', $c['river']['branches'][0]['value']);
        $this->assertTrue($c['river']['verdict']['agrees']);
        // أبريل ربح ٥٠٠: الجسرُ يمشي منه إلى مايو
        $this->assertTrue($c['bridge']['verdict']['agrees']);
        $steps = $c['bridge']['steps'];
        $this->assertSame(['500.000', '450.150'], [$steps[0]['value'], end($steps)['value']]);
        $this->assertTrue(BigDecimal::of('500')->plus(self::sum($steps))->isEqualTo('450.150'));
        $this->assertTrue($c['falls']['verdict']['agrees']);

        $cash = $this->charts('cashflow');
        $this->assertTrue($cash['bridge']['verdict']['agrees']);
        $this->assertTrue(BigDecimal::of($cash['s']['figures']['opening'])->plus(self::sum($cash['bridge']['steps']))->isEqualTo($cash['s']['figures']['closing']));
        $this->assertTrue($this->charts('balance')['sides']['verdict']['agrees']);
    }

    public function test_a_loss_is_a_named_source_and_a_missing_cost_is_drawn_without_a_size(): void
    {
        $this->chart();
        $this->entry('2026-05-02', [[10, '100', '0'], [40, '0', '100']]);
        $this->entry('2026-05-20', [[60, '150', '0'], [10, '0', '150']]);
        $r = $this->charts('profit')['river'];
        $this->assertSame(['loss', '50.000'], [end($r['sources'])['kind'], end($r['sources'])['value']]);
        $this->assertTrue($r['verdict']['agrees']);
        $gone = array_values(array_filter($r['branches'], fn ($x) => $x['kind'] === 'unknown'));
        $this->assertCount(1, $gone);
        $this->assertNull($gone[0]['value']);
        $this->actingAs($this->manager())->get(route('companybooks.statement', ['kind' => 'profit', 'company' => $this->co->id, 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']))
            ->assertOk()->assertSee('غيرُ معلوم')->assertSee('لم يغطّه الإيراد');
    }

    /** خطواتٌ لا تبلغ رقمَ النهاية: يُقال الفرقُ ولا يُصحَّح الرقمُ ليوافقها */
    public function test_a_difference_is_said(): void
    {
        $w = Walk::of('x', '؟', [['key' => 'a', 'label' => 'أ', 'kind' => 'total', 'value' => '10.500'], ['key' => 'b', 'label' => 'ب', 'kind' => 'up', 'value' => '2.250'], ['key' => 'c', 'label' => 'ج', 'kind' => 'total', 'value' => '12.751']], fn ($v) => (string) $v);
        $this->assertSame([false, '0.001'], [$w['verdict']['agrees'], $w['verdict']['difference']]);
        $this->assertStringContainsString('0.001', $w['verdict']['text']);
        $this->assertSame('12.751', $w['steps'][2]['value']);
        $gap = Walk::of('x', '؟', [['key' => 'a', 'label' => 'أ', 'kind' => 'total', 'value' => '1'], ['key' => 'b', 'label' => 'ب', 'kind' => 'gap', 'value' => '1'], ['key' => 'c', 'label' => 'ج', 'kind' => 'total', 'value' => '2']], fn ($v) => (string) $v);
        $this->assertFalse($gap['verdict']['agrees'], 'ما جُهل سببُه لا يُقال عنه «مطابق»');
    }

    /** كلُّ ماءٍ بمقياسٍ واحد: ضِعفُ المبلغ ضِعفُ السُمك، والداخلُ والخارجُ يملآن المجرى نفسَه */
    public function test_the_river_is_drawn_to_one_scale(): void
    {
        $n = fn (string $k, string $v) => ['key' => $k, 'label' => $k, 'value' => $v, 'kind' => 'out', 'open' => null];
        $r = River::draw([$n('a', '3000')], [$n('b', '2000'), $n('c', '1000')]);
        $this->assertGreaterThan(0, $r['trunk']['h']);
        $h = fn (string $d) => preg_match('/^M[\d.]+ ([\d.]+)C(?:[\d.]+ ){5}([\d.]+)V([\d.]+)/', $d, $m) ? (float) $m[3] - (float) $m[2] : null;
        $this->assertEqualsWithDelta($h($r['branches'][0]['d']), 2 * $h($r['branches'][1]['d']), 0.3);
        $this->assertEqualsWithDelta($r['trunk']['h'], $h($r['branches'][0]['d']) + $h($r['branches'][1]['d']), 0.3);
        $this->assertNull(River::draw([$n('a', '0')], []));
    }

    /** الجدولُ البديل: كلُّ مبلغٍ في الرسم مكتوبٌ نصّاً، والرسمُ نفسُه مخفيٌّ عن قارئ الشاشة */
    public function test_every_drawn_amount_is_written(): void
    {
        $this->story();
        $html = $this->actingAs($this->manager())->get(route('companybooks.statement', ['kind' => 'profit', 'company' => $this->co->id, 'period' => 'custom', 'from' => '2026-05-01', 'to' => '2026-05-31']))->assertOk()->getContent();
        $c = $this->charts('profit');
        $river = substr($html, (int) strpos($html, 'ch-river'));
        foreach ([...$c['river']['sources'], ...$c['river']['branches']] as $x) $this->assertStringContainsString(\App\Support\Money\Money::group($x['value']), $river);
        $this->assertDoesNotMatchRegularExpression('/<svg viewBox="0 0 100[^>]*(?<!aria-hidden="true" focusable="false")>/', $html);
    }
}
