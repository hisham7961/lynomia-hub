<?php

namespace Tests\Feature\Sources;

use App\Models\Company;
use App\Models\User;
use App\Support\Metrics\Commerce\OrderMargins;
use App\Support\Metrics\DateRange;
use App\Support\Metrics\SalesMetrics;
use App\Support\Platform\CompanyFeatures;
use App\Support\Reports\ReportCatalogue;
use App\Support\Reports\ReportRun;
use App\Support\Sources\Odoo\ReadModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** E-039: هامشُ أمر البيع من تكلفة بنوده. الناقصُ يُقال ناقصاً، والتكلفةُ لمن يراها */
class OrderMarginTest extends TestCase
{
    use MirrorFixture;

    private const SEES = ['fin' => ['v' => 1], 'plans' => ['v' => 1], 'clients' => ['v' => 1]];

    private User $boss;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->travelTo('2026-06-15 10:00:00');
        $this->synced($this->src, '2026-06-15 06:00:00');
        $this->on($this->co);
        $this->boss = $this->reader([$this->co->id], self::SEES);
    }

    private function on(Company $c, bool $on = true): void
    {
        CompanyFeatures::set($this->owner, OrderMargins::FEATURE, $c->id, $on, 'تجربة');
    }

    private function line(int $product, string $sold, string $quantity, ?string $cost): array
    {
        return [$product, $sold, ['quantity' => $quantity, 'unit_cost' => $cost]];
    }

    private function read(?User $u = null, string $show = 'all'): array
    {
        return OrderMargins::read($u ?? $this->boss, $this->co->id, DateRange::of('2026-05-01', '2026-05-31'), $show);
    }

    public function test_the_margin_is_what_is_left_after_the_cost_written_on_each_line(): void
    {
        $this->order('2026-05-03', [$this->line(1, '100.000', '4', '15.125'), $this->line(2, '9.500', '1', '3.200')]);
        $a = $this->read();
        $this->assertSame(['ok', '109.500', '63.700', '45.800', '41.8'], [$a['state'], $a['rows'][0]['revenue'], $a['rows'][0]['cost'], $a['rows'][0]['margin'], $a['rows'][0]['pct']]);
        $this->assertSame(['45.800', 0, 0], [$a['sums'][0]['margin'], $a['sums'][0]['incomplete'], $a['sums'][0]['losing']]);
    }

    public function test_an_order_with_a_line_of_unknown_cost_is_incomplete_and_leaves_the_total(): void
    {
        $this->order('2026-05-03', [$this->line(1, '100', '1', '60')]);
        $this->order('2026-05-04', [$this->line(1, '50', '1', '10'), $this->line(2, '70', '2', null)], ['name' => 'NULL']);
        $this->order('2026-05-05', [$this->line(1, '30', '1', '0')], ['name' => 'ZERO']);
        $this->order('2026-05-06', [$this->line(1, '20', '1', '25')], ['name' => 'LOSS']);
        // خصمٌ بنداً بالسالب، وبندٌ كميّتُه صفر: لا بضاعةَ فيهما
        $this->order('2026-05-07', [$this->line(1, '40', '1', '10'), $this->line(9, '-5', '1', '0'), $this->line(9, '0', '0', null)], ['name' => 'DISCOUNT']);
        $s = $this->read()['sums'][0];
        $this->assertSame([5, '305.000', 3, '155.000', '95.000', '60.000', 2, '150.000', 1], [$s['orders'], $s['revenue'], $s['whole'], $s['whole_revenue'], $s['cost'], $s['margin'], $s['incomplete'], $s['incomplete_revenue'], $s['losing']]);
        $this->assertSame(['ZERO', 'NULL'], array_column($this->read(show: 'missing')['rows'], 'name'));
        $this->assertSame([null, null, null], array_values(array_intersect_key($this->read(show: 'missing')['rows'][0], ['cost' => 1, 'margin' => 1, 'pct' => 1])));
        $this->assertSame(['LOSS'], array_column($this->read(show: 'loss')['rows'], 'name'));
        $this->assertSame(SalesMetrics::compare($this->boss, $this->q('2026-05-01', '2026-05-31'))->current, $s['revenue'], 'مبيعاتُ شاشة المبيعات نفسُها');
        $this->actingAs($this->boss)->get("/pricing?view=orders&company={$this->co->id}&period=last_month")->assertOk()->assertSee('60.000')->assertSee('ناقص')->assertSee('LOSS');
        $this->actingAs($this->boss)->get('/pricing')->assertOk()->assertSee('هامش أوامر البيع');
    }

    /** ما ينقص جملةٌ تُقرأ: الصفحةُ والملفُّ والجوال يطبعونها كما هي */
    public function test_a_report_with_an_order_of_unknown_cost_opens_and_downloads(): void
    {
        $this->order('2026-05-03', [$this->line(1, '100', '1', '60')]);
        $this->order('2026-05-04', [$this->line(1, '70', '2', null)]);
        $q = ['company' => $this->co->id, 'period' => 'last_month'];
        $gaps = ReportRun::open($this->boss, 'order_margin', $q)->answer()['gaps'];
        $this->assertCount(1, $gaps);
        $this->assertIsString($gaps[0]);
        $this->assertStringContainsString('ناقصةُ التكلفة', $gaps[0]);
        \Illuminate\Support\Facades\Storage::fake('local');
        $u = $this->reader([$this->co->id], array_replace_recursive(self::SEES, ['plans' => ['export' => 1], 'fin' => ['export' => 1]]));
        $this->actingAs($u)->get(route('reportcenter.show', ['key' => 'order_margin'] + $q))->assertOk()->assertSee($gaps[0]);
        $to = $this->actingAs($u)->post(route('reportcenter.export', 'order_margin'), $q)->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('ناقصةُ التكلفة', $this->actingAs($u)->get($to)->assertOk()->streamedContent());
    }

    public function test_currencies_stand_apart_and_need_no_rate(): void
    {
        $this->order('2026-05-03', [$this->line(1, '100', '1', '60')]);
        $this->order('2026-05-04', [$this->line(1, '10', '1', '4')], ['currency_code' => 'USD']);
        $a = $this->read();
        $this->assertSame([['KWD', '40.000'], ['USD', '6.00']], array_map(fn ($s) => [$s['currency'], $s['margin']], $a['sums']));
        $r = ReportRun::open($this->boss, 'order_margin', ['company' => $this->co->id, 'period' => 'last_month']);
        $this->assertSame(['40.000', 1], [$r?->answer()['headline']['value'], $r->count()]);
        $this->assertCount(1, $r->rows()[0]);
        $this->assertStringContainsString('أمر واحد', implode(' ', $r->answer()['notes']));
        $r->hold(100);
        $this->assertSame(['100.000'], array_map(fn ($x) => $x['cells']['revenue'], $r->rows()[0]));
    }

    public function test_the_cost_is_for_who_sees_it(): void
    {
        $this->order('2026-05-03', [$this->line(1, '100', '1', '61.111')]);
        foreach ([['plans' => ['v' => 1, 'f' => ['unitCost' => 'hide']]], ['services' => ['v' => 1, 'f' => ['cost' => 'hide']]]] as $hide) {
            $u = $this->reader([$this->co->id], $hide + self::SEES);
            if (OrderMargins::denied($u) === null) $u = $this->hide($u, array_key_first($hide), $hide === [] ? '' : ($hide['plans'] ?? null ? 'unitCost' : 'cost'));
            $this->assertSame('التكلفةُ محجوبةٌ عن دورك', OrderMargins::denied($u));
            $this->actingAs($u)->get('/pricing?view=orders')->assertForbidden();
            $this->actingAs($u)->get('/pricing')->assertOk()->assertDontSee('هامش أوامر البيع')->assertDontSee('61.111');
            $this->assertNull(ReportCatalogue::find($u, 'order_margin'));
            $this->assertSame([], $this->read($u)['rows']);
        }
        $noFin = $this->reader([$this->co->id], ['plans' => ['v' => 1]]);
        $this->actingAs($noFin)->get('/pricing?view=orders')->assertForbidden();
        $this->actingAs($this->reader([$this->co->id], ['fin' => ['v' => 1]]))->get('/pricing?view=orders')->assertForbidden();
        // واسمُ العميل بحقّه وحدَه
        $this->customer(7, 'عميلٌ سرّي');
        $this->assertSame('عميلٌ سرّي', $this->read()['rows'][0]['customer']);
        $this->assertNull($this->read($this->reader([$this->co->id], ['fin' => ['v' => 1], 'plans' => ['v' => 1]]))['rows'][0]['customer']);
    }

    private function hide(User $u, string $module, string $field): User
    {
        $m = $u->role->matrix;
        $m[$module] = ['v' => 1];
        $u->role->forceFill(['matrix' => $m, 'field_rules' => [$module => [$field => 'hide']]])->save();

        return $u->fresh();
    }

    public function test_another_company_and_a_company_with_the_feature_off_are_not_there(): void
    {
        $other = $this->company('شركة باء');
        $this->synced($two = $this->source($other, 'KWD', 2), '2026-06-15 06:00:00');
        $this->on($other);
        $this->order('2026-05-03', [$this->line(1, '777', '1', '1')], ['name' => 'OTHER'], $two);
        $this->actingAs($this->boss)->get("/pricing?view=orders&company={$other->id}")->assertNotFound();
        $this->assertSame([], OrderMargins::read($this->boss, $other->id, DateRange::of('2026-05-01', '2026-05-31'))['rows']);
        $this->on($this->co, false);
        $this->actingAs($this->boss)->get('/pricing?view=orders')->assertNotFound();
        $this->actingAs($this->boss)->get('/pricing')->assertOk()->assertDontSee('هامش أوامر البيع');
        $this->assertNull(ReportCatalogue::find($this->boss, 'order_margin'));
    }

    public function test_no_cost_anywhere_says_why_and_before_the_migration_the_import_goes_on(): void
    {
        $this->order('2026-05-03', [$this->line(1, '100', '1', null)]);
        $a = $this->read();
        $this->assertNull($a['sums'][0]['margin']);
        $this->assertStringContainsString('هامش المبيعات', implode(' ', $a['notes']));
        $this->assertSame(3, ReadModels::version('order_lines'));
        Schema::table('odoo_sales_order_lines', fn ($t) => $t->dropColumn('unit_cost'));
        \App\Support\Platform\SchemaCache::flush();
        $this->assertSame(2, ReadModels::version('order_lines'));
        $this->assertNotSame('ok', $this->read()['state']);
        $this->actingAs($this->boss)->get('/pricing?view=orders')->assertOk();
    }

    /** المرتجعُ يُقال بجانب الهامش ولا يُنقصه، وما لم يُستورد غيرُ معلومٍ لا صفر */
    public function test_refunds_are_said_beside_the_margin_and_never_subtracted(): void
    {
        $this->order('2026-05-10', [$this->line(1, '100', '1', '60')]);
        $this->invoice('2026-05-20', '30', [], ['move_type' => 'out_refund']);
        $this->invoice('2026-05-21', '5', [], ['move_type' => 'out_refund', 'currency_code' => 'USD']);
        $this->invoice('2026-04-20', '900', [], ['move_type' => 'out_refund']);
        $this->invoice('2026-05-22', '800', [], ['move_type' => 'out_refund', 'state' => 'draft']);
        $a = $this->read();
        $this->assertSame('40.000', $a['sums'][0]['margin']);
        $this->assertSame([['KWD', '30.000', 1], ['USD', '5.00', 1]], array_map(fn ($r) => [$r['currency'], $r['amount'], $r['documents']], $a['refunds']));
        $url = route('pricing', ['view' => 'orders', 'company' => $this->co->id, 'period' => 'last_month']);
        $this->actingAs($this->boss)->get($url)->assertOk()->assertSee('ولم يُطرح من الهامش');
        DB::table('odoo_sync_cursors')->where('entity', 'like', 'invoices%')->update(['first_completed_at' => null]);
        $this->assertNull($this->read()['refunds']);
        $this->get($url)->assertOk()->assertSee('المرتجعُ في هذه الأيام غيرُ معلوم');
    }
}
