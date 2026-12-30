<?php

namespace Tests\Feature\Sales;

use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesDays;
use App\Support\Metrics\SalesMetrics;
use App\Support\Money\Money;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** **مبيعاتُ كلِّ يوم** (F-011): تساوي رقمَ الشاشة إلى الفلس، واليومُ المجهولُ ليس صفراً، ولا يراها من لا يرى الشاشة */
class SalesDaysTest extends TestCase
{
    use MirrorFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-09-10 09:00', config('app.timezone')));
        Cache::flush();
        $this->bootMirror();
        $this->synced($this->src, '2026-09-09 20:59:59');
    }

    private function days(?\App\Models\User $u = null, string $metric = MetricRegistry::CONFIRMED): ?array
    {
        return SalesDays::for($u ?? $this->owner, $this->co->id, MetricRegistry::get($metric));
    }

    public function test_مجموعُ_الأيّام_يساوي_رقمَ_الشاشة_إلى_الفلس(): void
    {
        foreach (range(6, 9) as $m) $this->rate('USD', 'KWD', "0.30{$m}", "2026-0{$m}-01");
        for ($i = 0; $i < 70; $i++) {
            $day = date('Y-m-d', strtotime('2026-06-08 UTC') + 86400 * (($i * 37) % 97));
            $this->order($day, [[null, ($i * 13 + 5) . '.' . sprintf('%03d', $i * 31 % 1000)], [null, '0.001']], ['currency_code' => $i % 7 === 3 ? 'USD' : 'KWD', 'state' => $i % 11 === 0 ? 'draft' : 'sale']);
        }
        $d = $this->days();
        $this->assertSame(['2026-06-11', '2026-09-09', 'KWD', null], [$d['from'], $d['to'], $d['currency'], $d['gap']]);
        $this->assertCount(SalesDays::WEEKS * 7, $d['days']);
        $sum = array_reduce($d['days'], fn (BigDecimal $c, BigDecimal $v) => $c->plus($v), BigDecimal::zero());
        $this->assertSame(SalesMetrics::compare($this->owner, $this->q($d['from'], $d['to']))->current, Money::of($sum, 'KWD')->toString());
        $this->assertTrue(collect($d['days'])->contains(fn ($v) => $v->isZero()) && collect($d['days'])->contains(fn ($v) => $v->isPositive()), 'وفيها أيّامُ صفرٍ وأيّامُ بيع');
    }

    public function test_ما_لم_يُستورد_وما_ينقصه_سعرٌ_وما_سبق_أوّلَ_مستندٍ_مجهولٌ_بسببه(): void
    {
        $this->synced($this->src, '2026-09-05 20:59:59', '2026-08-01');
        $this->order('2026-08-10', [[null, '5']], ['currency_code' => 'USD']);
        $this->order('2026-08-11', [[null, '7']]);
        $d = $this->days();
        $this->assertSame('سبق أوّلَ مستندٍ مستورد، أو لم يكتمل استيرادُه بعد، أو ينقصه سعرُ صرف', $d['gap']);
        $this->assertSame(['2026-08-01', '2026-09-05'], [array_key_first($d['days']), array_key_last($d['days'])]);
        $this->assertNull($d['days']['2026-08-10'], 'دولارٌ بلا سعرٍ لا يصير صفراً');
        $this->assertTrue($d['days']['2026-08-11']->isEqualTo(7) && $d['days']['2026-08-12']->isZero());
        $html = $this->actingAs($this->owner)->get(route('companysales.index', ['company' => $this->co->id]))->assertOk()->getContent();
        $this->assertStringContainsString('2026-09-07: بلا بيانات', $html);
        $this->assertStringContainsString('2026-08-12: 0.000', $html);
        $this->assertStringContainsString('بلا بيانات: ' . $d['gap'], $html);
    }

    public function test_الفواتيرُ_بمرتجعاتها_وفتحُ_اليوم_يفتح_مستنداته(): void
    {
        $this->invoice('2026-09-02', '90', []);
        $this->invoice('2026-09-03', '40', [], ['move_type' => 'out_refund']);
        $this->order('2026-09-02', [[null, '500']]);
        $d = $this->days(null, MetricRegistry::INVOICED);
        $this->assertTrue($d['days']['2026-09-02']->isEqualTo(90) && $d['days']['2026-09-03']->isEqualTo(-40), 'الفواتيرُ وحدَها، والمرتجعُ ينقص يومَه');
        $html = $this->actingAs($this->owner)->get(route('companysales.index', ['company' => $this->co->id, 'metric' => MetricRegistry::INVOICED]))->assertOk()
            ->assertSee('في أيِّ يومٍ نفوتر؟')->assertSee('المرتجعُ فيه أكثر')->getContent();
        $this->assertSame(1, preg_match('#<a href="([^"]+from=2026-09-02[^"]+)"><bdi dir="ltr">90\.000</bdi></a>#', $html, $m), 'كلُّ يومٍ معلومٍ يفتح مستنداته');
        $this->get(html_entity_decode($m[1]))->assertOk()->assertSee('90.000')->assertDontSee('500.000');
    }

    public function test_لا_أيّامَ_لمن_لا_يرى_الرقم(): void
    {
        $this->order('2026-09-02', [[null, '731.125']]);
        $other = $this->company('شركة باء');
        $this->assertNotNull($this->days($this->reader([$this->co->id])));
        $this->assertNull($this->days($this->reader([$other->id])), 'شركةٌ ليست له');
        $this->assertNull($this->days($this->reader([$this->co->id], ['tasks' => ['v' => 1]])), 'بلا وحدة الماليّة');
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إطفاء');
        $this->assertNull($this->days(), 'والقدرةُ مطفأة');
    }
}
