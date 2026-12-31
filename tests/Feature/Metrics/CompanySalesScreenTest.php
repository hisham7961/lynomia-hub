<?php

namespace Tests\Feature\Metrics;

use App\Support\Finance\Currency;
use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesMetrics;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\InformationArchitecture;
use App\Support\Sources\MirrorScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CompanySalesScreenTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-06-21 10:00:00');   // أمس = ٢٠ يونيو
        $this->bootMirror();
        $this->synced($this->src, '2026-06-21 06:00:00');
    }

    protected function tearDown(): void
    {
        Currency::flush();
        parent::tearDown();
    }

    private function url(array $x = [], string $name = 'companysales.index'): string
    {
        return route($name, $x + ['company' => $this->co->id]);
    }

    public function test_the_screen_shows_change_cause_source_and_links_to_evidence(): void
    {
        $this->product(1, 'أجهزة قياس');
        $this->product(2, 'قفازات');
        $this->order('2026-06-05', [[1, '1234.567']]);
        $this->order('2026-05-05', [[1, '1000.001'], [2, '500']]);
        $html = $this->actingAs($this->owner)->get($this->url())->assertOk()
            ->assertSeeInOrder(['المبيعات المؤكدة نقصت', '−265.434', '1,234.567', '1,500.001', 'ما الذي صنع الفرق', 'قفازات', 'توقّف', '−500.000', 'أجهزة قياس', '+234.566', 'من أين هذا الرقم', '2026-06-21 09:00'])
            ->assertSee('من 2026-06-01 إلى 2026-06-20')->assertSee('من 2026-05-01 إلى 2026-05-20')->getContent();
        $main = substr($html, (int) strpos($html, 'class="sl-ask"'));
        $this->assertDoesNotMatchRegularExpression('/\son[a-z]+=/', substr($main, 0, (int) strpos($main, 'sl-src')), 'لا معالجَ مضمَّناً');
        $this->assertStringContainsString('group=' . urlencode('p:' . $this->src->connection_id . ':1'), html_entity_decode($html));
    }

    public function test_evidence_adds_up_to_the_figure_and_hides_customers_from_those_who_may_not(): void
    {
        DB::table('odoo_partners')->insert(['id' => (string) Str::uuid(), 'connection_id' => $this->src->connection_id, 'odoo_id' => 7, 'name' => 'عميلٌ سرّيّ']);
        for ($i = 1; $i <= 55; $i++) $this->order('2026-06-' . sprintf('%02d', 1 + $i % 20), [[1, '1.005'], [2, '2']]);
        $key = 'p:' . $this->src->connection_id . ':1';
        $x = ['metric' => MetricRegistry::CONFIRMED, 'from' => '2026-06-01', 'to' => '2026-06-20'];
        $figure = SalesMetrics::compare($this->owner, $this->q('2026-06-01', '2026-06-20', 'product'))->toArray();
        $this->assertSame(['165.275', '55.275'], [$figure['current'], collect($figure['groups'])->firstWhere('key', $key)['current']]);

        $this->actingAs($this->owner)->get($this->url($x, 'companysales.evidence'))->assertOk()->assertSee('165.275')->assertSee('عميلٌ سرّيّ')->assertSee('55 سجلاً')->assertSee('قُرئت من أودو حتى');
        $two = $this->get($this->url($x + ['by' => 'product', 'group' => $key, 'page' => 2], 'companysales.evidence'))->assertOk()->assertSee('55.275')->getContent();
        $this->assertSame(5, substr_count($two, '<th scope="row">'));

        $plain = $this->reader([$this->co->id]);
        $this->actingAs($plain)->get($this->url($x, 'companysales.evidence'))->assertOk()->assertSee('165.275')->assertDontSee('عميلٌ سرّيّ')->assertSee('أسماءُ العملاء لا تظهر لحسابك');
    }

    public function test_invoice_evidence_signs_refunds(): void
    {
        $this->invoice('2026-06-02', '100', [[1, '100']]);
        $this->invoice('2026-06-03', '30.125', [[null, '30.125']], ['move_type' => 'out_refund']);
        $x = ['metric' => MetricRegistry::INVOICED, 'from' => '2026-06-01', 'to' => '2026-06-20'];
        $this->actingAs($this->owner)->get($this->url($x, 'companysales.evidence'))->assertOk()->assertSeeInOrder(['69.875', 'مرتجع', '−30.125', 'فاتورة', '100.000']);
        $this->get($this->url($x + ['by' => 'product', 'group' => 'none'], 'companysales.evidence'))->assertOk()->assertSeeInOrder(['بلا منتج', '−30.125', '−30.125'])->assertDontSee('100.000');
    }

    public function test_another_company_or_a_crafted_group_is_not_found(): void
    {
        $b = $this->company('شركة باء');
        $sb = $this->source($b, 'KWD');
        $this->order('2026-06-05', [[1, '700']], [], $sb);
        $u = $this->reader([$this->co->id]);
        $x = ['metric' => MetricRegistry::CONFIRMED, 'from' => '2026-06-01', 'to' => '2026-06-20'];
        $this->actingAs($u)->get($this->url(['company' => $b->id]))->assertNotFound();
        $this->get($this->url(['company' => $b->id] + $x, 'companysales.evidence'))->assertNotFound();
        $this->get($this->url($x + ['by' => 'product', 'group' => 'p:' . $sb->connection_id . ':1'], 'companysales.evidence'))->assertOk()->assertDontSee('700.000');
        foreach ([['group' => "p:x' or 1=1:1"], ['group' => 'w:' . $sb->connection_id . ':1'], ['from' => 'x'], ['metric' => 'sales.none']] as $bad) {
            $this->get($this->url($bad + $x + ['by' => 'product'], 'companysales.evidence'))->assertNotFound();
        }
        $this->get($this->url())->assertOk()->assertDontSee('شركة باء');
    }

    public function test_unknown_states_say_so_and_bad_dates_do_not_break_the_page(): void
    {
        DB::table('odoo_sync_cursors')->update(['first_completed_at' => null]);
        $this->actingAs($this->owner)->get($this->url())->assertOk()->assertSee('غير متاحة')->assertSee('مجهولٌ لا صفر')->assertDontSee('0.000');
        $this->synced($this->src, '2026-06-21 06:00:00');
        $this->get($this->url())->assertOk()->assertSee('هذا صفرٌ مقروءٌ من المصدر');
        $this->get($this->url(['period' => 'custom', 'from' => '2026-13-40', 'to' => '']))->assertOk()->assertSee('تعذّرت قراءةُ الفترة');
        $this->get($this->url(['period' => ['x'], 'metric' => 'zzz', 'company' => ['x'], 'by' => ['y']]))->assertOk();
        $this->get($this->url(['period' => 'custom', 'from' => ['x'], 'to' => ['y']]))->assertOk()->assertSee('تعذّرت قراءةُ الفترة');
        $this->get($this->url(['metric' => ['x'], 'group' => ['y']], 'companysales.evidence'))->assertNotFound();
    }

    /** الرابطُ يظهر لمن يُفتح له البابُ وحدَه */
    public function test_navigation_offer_matches_the_door(): void
    {
        $ia = InformationArchitecture::make();
        $ok = $this->reader([$this->co->id]);
        $blind = $this->reader([], role: ['field_rules' => ['fin' => ['total' => 'hide']]]);
        $this->assertTrue($ia->guard('company_sales', $ok));
        $this->actingAs($ok)->get(route('companysales.index'))->assertOk();
        $this->assertFalse($ia->guard('company_sales', $blind));
        $this->actingAs($blind)->get(route('companysales.index'))->assertForbidden();
        $this->assertStringNotContainsString('company-sales', $this->actingAs($blind)->get('/')->getContent());

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        $this->assertFalse($ia->guard('company_sales', $ok), 'لا شركةَ مفعَّلة: لا رابط');
        $this->actingAs($this->owner)->get(route('companysales.index'))->assertOk()->assertSee('لا شركةَ مفعَّلة');
    }

    public function test_presets_end_yesterday(): void
    {
        $p = fn ($k) => array_slice(\App\Support\Insights\Sales\SalesScreen::preset($k)->toArray(), 0, 2);
        $this->assertSame(['from' => '2026-06-01', 'to' => '2026-06-20'], $p('month'));
        $this->assertSame(['from' => '2026-05-01', 'to' => '2026-05-31'], $p('last_month'));
        $this->assertSame(['from' => '2026-04-01', 'to' => '2026-06-20'], $p('quarter'));
        $this->travelTo('2026-06-01 08:00:00');
        $this->assertSame(['from' => '2026-05-01', 'to' => '2026-05-31'], $p('month'), 'أوّلَ الشهر: الشهرُ المنتهي كاملاً');
        $this->assertSame(['from' => '2026-05-01', 'to' => '2026-05-31'], $p('last_month'));
    }
}
