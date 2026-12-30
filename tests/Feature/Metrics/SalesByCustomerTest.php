<?php

namespace Tests\Feature\Metrics;

use App\Support\Metrics\MetricRegistry;
use App\Support\Metrics\SalesEvidence;
use App\Support\Metrics\SalesMetrics;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Tests\TestCase;

/** المبيعاتُ بالعميل التجاريّ: لمن يرى الأسماءَ وحدَه، ومجموعُ الصفوف هو الرقم */
class SalesByCustomerTest extends TestCase
{
    use MirrorFixture;

    private const NAMES = ['fin' => ['v' => 1], 'clients' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-31 23:59:58');
        $this->bootMirror();
        $this->customer(7, 'صيدليةُ الواحة');
        $this->customer(71, 'فرعُ السالمية', 7);
        $this->customer(8, 'عيادةُ النور', 8);
    }

    public function test_فروعُ_العميل_التجاريّ_صفٌّ_واحد_والمجموعُ_هو_الرقم(): void
    {
        $this->order('2026-10-05', [[1, '100'], [2, '50']]);
        $this->order('2026-10-06', [[1, '30']], ['partner_odoo_id' => 71]);
        $this->order('2026-10-07', [[1, '20.500']], ['partner_odoo_id' => 8]);
        $this->order('2026-10-08', [[1, '9']], ['partner_odoo_id' => null]);
        $this->order('2026-10-09', [[1, '5']], ['partner_odoo_id' => 99]);
        $this->order('2026-09-09', [[1, '40']], ['partner_odoo_id' => 8]);

        $a = SalesMetrics::compare($this->reader([$this->co->id], self::NAMES), $this->q('2026-10-01', '2026-10-31', 'customer'))->toArray();
        $this->assertSame('214.500', $a['current']);
        $this->assertAddsUp($a);
        $rows = self::rows($a);
        $this->assertSame(['180.000', '0.000'], array_slice($rows['صيدليةُ الواحة'], 0, 2));
        $this->assertSame(['20.500', '40.000'], array_slice($rows['عيادةُ النور'], 0, 2));
        $this->assertSame('9.000', $rows['بلا عميل'][0]);
        $this->assertSame('5.000', $rows['عميل رقم 99 (لم يُستورد اسمُه)'][0]);
        $this->assertArrayNotHasKey('فرعُ السالمية', $rows);
    }

    public function test_الفواتيرُ_بالعميل_من_رؤوسها_والمرتجعُ_يُطرح(): void
    {
        $this->invoice('2026-10-05', '100', [[1, '99.990']]);
        $this->invoice('2026-10-06', '25', [[1, '25']], ['move_type' => 'out_refund', 'partner_odoo_id' => 71]);
        $u = $this->reader([$this->co->id], self::NAMES);
        $a = SalesMetrics::compare($u, $this->q('2026-10-01', '2026-10-31', 'customer', MetricRegistry::INVOICED))->toArray();
        $this->assertSame('75.000', $a['current']);
        $this->assertAddsUp($a);
        $this->assertSame('75.000', self::rows($a)['صيدليةُ الواحة'][0]);

        $e = SalesEvidence::page($u, MetricRegistry::INVOICED, $this->co->id, \App\Support\Metrics\DateRange::of('2026-10-01', '2026-10-31'), 'customer', "c:{$this->src->connection_id}:7");
        $this->assertSame([2, '75.000', 'صيدليةُ الواحة', ['−25.000', '100.000']], [$e['rows']->total(), $e['total'], $e['label'], array_column($e['rows']->items(), 'amount')]);
    }

    public function test_من_لا_يرى_الأسماء_لا_يأخذ_تفصيلاً_ولا_مستندات_عميل(): void
    {
        $this->order('2026-10-05', [[1, '100']]);
        $key = "c:{$this->src->connection_id}:7";
        $range = \App\Support\Metrics\DateRange::of('2026-10-01', '2026-10-31');
        foreach ([['fin' => ['v' => 1]], self::NAMES] as $i => $matrix) {
            $u = $this->reader([$this->co->id], $matrix, $i === 1 ? ['field_rules' => ['fin' => ['partner' => 'hide']]] : []);
            $a = SalesMetrics::compare($u, $this->q('2026-10-01', '2026-10-31', 'customer'))->toArray();
            $this->assertSame(['100.000', [], 'أسماءُ العملاء محجوبةٌ عن حسابك، فلا تفصيلَ بها'], [$a['current'], $a['groups'], $a['groups_reason']['text']]);
            $this->assertNull(SalesEvidence::page($u, MetricRegistry::CONFIRMED, $this->co->id, $range, 'customer', $key));
            $this->actingAs($u)->get(route('companysales.evidence', ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2026-10-01', 'to' => '2026-10-31', 'by' => 'customer', 'group' => $key]))->assertNotFound();
            $this->get(route('companysales.index', ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31', 'by' => 'customer']))
                ->assertOk()->assertDontSee('صيدليةُ الواحة')->assertDontSee('by=customer');
        }
        $this->actingAs($this->reader([$this->co->id], self::NAMES))->get(route('companysales.index', ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-10-31', 'by' => 'customer']))
            ->assertOk()->assertSee('صيدليةُ الواحة')->assertSee('by=customer', false);
        $this->assertSame([], SalesMetrics::compareForCompany($this->co->id, $this->q('2026-10-01', '2026-10-31', 'customer'))->toArray()['groups'], 'المجدولُ بلا قارئ');
    }

    public function test_حسابان_لهما_المعرّفات_نفسُها_لا_يختلطان_والشركةُ_الأخرى_والقدرةُ_المطفأة(): void
    {
        $other = $this->company('شركة باء');
        $s2 = $this->source($other, 'KWD');
        $this->synced($s2);
        $this->customer(7, 'عميلُ باء', null, $s2);
        $this->order('2026-10-05', [[1, '100']]);
        $this->order('2026-10-05', [[1, '77']], [], $s2);
        $u = $this->reader([$other->id], self::NAMES);
        $a = SalesMetrics::compare($u, $this->q('2026-10-01', '2026-10-31', 'customer', c: $other))->toArray();
        $this->assertSame(['عميلُ باء' => '77.000'], array_map(fn ($r) => $r[0], self::rows($a)));
        $range = \App\Support\Metrics\DateRange::of('2026-10-01', '2026-10-31');
        $this->assertSame([], SalesMetrics::compare($u, $this->q('2026-10-01', '2026-10-31', 'customer'))->toArray()['groups']);

        // مفتاحُ عميلٍ من حسابٍ آخر: لا مستند، ولا يُقال اسمُه
        $e = SalesEvidence::page($u, MetricRegistry::CONFIRMED, $other->id, $range, 'customer', "c:{$this->src->connection_id}:7");
        $this->assertSame([0, '0.000', 'عميل'], [$e['rows']->total(), $e['total'], $e['label']]);

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $other->id, false, 'إيقاف');
        $this->assertSame('no_source', SalesMetrics::compare($u, $this->q('2026-10-01', '2026-10-31', 'customer', c: $other))->toArray()['state']);
    }
}
