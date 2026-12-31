<?php

namespace Tests\Feature\Partials;

use App\Models\FinDocument;
use App\Support\Finance\MonthCards;
use App\Support\Metrics\MetricRegistry;
use Tests\TestCase;
use Tests\Feature\Metrics\MirrorFixture;

/** الرقمُ يفتح ما صنعه: القناةُ أصنافَها، وبطاقةُ التقرير مستنداتِها، ومجموعُ المفتوح هو الرقم */
class OpensItsRowsTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->travelTo('2026-06-21 12:00:00');
        $this->synced($this->src, '2026-06-21 06:00:00');
        $this->product(1, 'عطر');
        $this->product(2, 'بخور');
    }

    private function url(array $x = [], string $route = 'companysales.index'): string
    {
        return route($route, $x + ['company' => $this->co->id]);
    }

    public function test_القناة_تفتح_اصنافها_ومجموعها_صف_القناة(): void
    {
        $shop = ['website_odoo_id' => 4, 'website_name' => 'متجر الكويت', 'team_odoo_id' => 9, 'team_name' => 'المبيعات'];
        $this->order('2026-06-05', [[1, '10.500'], [2, '5']], $shop);
        $this->order('2026-06-06', [[1, '70']], ['team_odoo_id' => 9, 'team_name' => 'المبيعات']);
        $this->order('2026-05-05', [[2, '4']], $shop);
        $key = "w:{$this->src->connection_id}:4";
        $this->actingAs($this->owner);

        $all = $this->get($this->url(['by' => 'channel']))->assertOk()->assertSee('متجر الكويت')->viewData('a');
        $row = collect($all['groups'])->firstWhere('key', $key);
        $this->assertSame(['15.500', '4.000'], [$row['current'], $row['previous']]);

        $r = $this->get($this->url(['by' => 'product', 'within' => $key]))->assertOk()->assertSee('قناة «متجر الكويت» وحدها')->assertSee('عطر');
        $a = $r->viewData('a');
        $this->assertSame([$row['current'], $row['previous'], $row['delta']], [$a['current'], $a['previous'], $a['delta']]);
        $this->assertAddsUp($a);
        $this->assertSame('10.500', collect($a['groups'])->firstWhere('key', "p:{$this->src->connection_id}:1")['current']);

        // والمستنداتُ خلف صنفٍ فيها منها وحدها
        $x = ['metric' => MetricRegistry::CONFIRMED, 'from' => '2026-06-01', 'to' => '2026-06-20', 'within' => $key, 'by' => 'product', 'group' => "p:{$this->src->connection_id}:1"];
        $this->get($this->url($x, 'companysales.evidence'))->assertOk()->assertSee('10.500')->assertDontSee('70.000')->assertDontSee('80.500');
    }

    public function test_قناة_ليست_لهذه_الشركة_او_مفتاح_محرف_لا_يقول_شيئا(): void
    {
        $b = $this->company('شركة باء');
        $sb = $this->source($b, 'KWD');
        $this->order('2026-06-05', [[1, '700']], ['website_odoo_id' => 6, 'website_name' => 'متجر سري'], $sb);
        $u = $this->reader([$this->co->id]);
        $this->actingAs($u)->get($this->url(['within' => "w:{$sb->connection_id}:6"]))->assertOk()->assertDontSee('700.000')->assertDontSee('متجر سري');
        foreach (["w:x' or 1=1:1", 'p:' . $sb->connection_id . ':1', ['x']] as $bad) $this->get($this->url(['within' => $bad]))->assertOk()->assertDontSee('المعروض قناة');
        $this->get($this->url(['metric' => MetricRegistry::CONFIRMED, 'from' => '2026-06-01', 'to' => '2026-06-20', 'within' => 'zz'], 'companysales.evidence'))->assertNotFound();
        $this->get($this->url(['metric' => MetricRegistry::INVOICED, 'within' => 'none']))->assertOk()->assertDontSee('المعروض قناة');
    }

    public function test_بطاقات_التقرير_المالي_تفتح_قوائم_مجموعها_رقمها(): void
    {
        $doc = fn (string $kind, string $total, string $day, ?string $state = 'مرسلة') => FinDocument::create(['doc_no' => 'D' . random_int(100000, 999999), 'kind' => $kind, 'total' => $total, 'date' => $day, 'state' => $state, 'company_id' => $this->co->id]);
        $doc('فاتورة مبيعات', '100', '2026-06-01');
        $doc('فاتورة مبيعات', '30', '2026-06-20', 'مدفوعة');
        $doc('فاتورة مبيعات', '999', '2026-06-10', 'ملغاة');
        $doc('فاتورة مبيعات', '888', '2026-05-31');
        $doc('دفعة واردة', '40', '2026-06-03');
        $doc('مصروف', '7', '2026-06-04');
        $doc('فاتورة مشتريات', '9', '2026-06-04');
        $doc('دفعة صادرة', '3', '2026-06-04');
        $this->actingAs($this->owner);
        $page = $this->get(route('reports.finance'))->assertOk();
        $cards = $page->viewData('cards');
        foreach (['billed' => 130, 'got' => 40, 'owed' => 16, 'sent' => 3] as $part => $sum) {
            $this->assertEquals($sum, $cards[$part]);
            $page->assertSee(route('m.index', ['fin', 'month' => $part]), false);
            $rows = $this->get(route('m.index', ['fin', 'month' => $part]))->assertOk()->assertSee(MonthCards::PARTS[$part][0])->viewData('rows');
            $this->assertEquals($sum, collect($rows->items())->sum('total'), $part);
        }
        $this->get(route('m.index', ['fin', 'month' => 'x']))->assertOk();

        $u = $this->reader([$this->co->id], ['fin' => ['v' => 1]], ['field_rules' => ['fin' => ['state' => 'hide']]]);
        $this->actingAs($u)->get(route('reports.finance'))->assertDontSee('month=billed', false);
        $this->assertSame(7 + 1, $this->get(route('m.index', ['fin', 'month' => 'sent']))->viewData('rows')->total(), 'ترشيحٌ بحالةٍ محجوبة يقولها');
    }
}
