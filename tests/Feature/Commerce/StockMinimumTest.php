<?php

namespace Tests\Feature\Commerce;

use App\Models\AuditEntry;
use App\Models\Setting;
use App\Support\Ai\Ask\AskPolicy;
use App\Support\Ai\Ask\AskTools;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Commerce\StockMinimums;
use App\Support\Platform\CompanyFeatures;
use App\Support\Platform\SchemaCache;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** حدٌّ أدنى يكتبه إنسانٌ لصنف: يُحين طلبَه ويُبنى عليه الاقتراح، ولا ينشئ شراء (C-033) */
class StockMinimumTest extends TestCase
{
    use MirrorFixture;

    private const EDITS = ['fin' => ['v' => 1], 'stock' => ['v' => 1, 'e' => 1], 'purchases' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:10', config('app.timezone')));
        $this->bootMirror();
        $this->supplied();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
        $this->item(11, 'كريم الشمس');
        $this->item(12, 'صنفٌ راكد');
        $this->order('2026-08-01', [[11, '1', ['quantity' => '5']]]);
        $this->order('2026-12-01', [[11, '1', ['quantity' => '90']]]);
        $this->stock(11, '100');
        $this->stock(12, '4');
    }

    private function key(int $id): string
    {
        return "p:{$this->src->connection_id}:{$id}";
    }

    private function row(int $id, array $matrix = self::EDITS): array
    {
        $r = StockBook::forReader($this->reader([$this->co->id], $matrix), $this->co->id)->rows()[$this->key($id)];

        return [$r['state'], $r['minimum'], $r['suggest'], $r['suggest_from']];
    }

    private function write(int $id, string $q, array $matrix = self::EDITS): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->reader([$this->co->id], $matrix))->post(route('companystock.minimum'), ['company' => $this->co->id, 'item' => $this->key($id), 'minimum' => $q]);
    }

    public function test_من_كتب_حدّاً_يحين_الطلبُ_عنده_ولا_شراءَ_يُنشأ(): void
    {
        $this->assertSame(['idle', null, null, null], $this->row(12));
        $this->assertSame(['ok', null, null, null], $this->row(11));
        $orders = [DB::table('odoo_purchase_orders')->count(), DB::table('purchases')->count(), DB::table('outbox')->count()];

        $this->write(12, '10')->assertRedirect()->assertSessionHas('ok');
        $this->write(11, '120.5')->assertRedirect();
        $this->assertSame(['reorder', '10', '6', 'minimum'], $this->row(12), 'بلا بيعٍ حديثٍ وله حدّ');
        $this->assertSame(['reorder', '120.5', '21', 'minimum'], $this->row(11));
        $this->assertSame($orders, [DB::table('odoo_purchase_orders')->count(), DB::table('purchases')->count(), DB::table('outbox')->count()]);

        $u = $this->reader([$this->co->id], self::EDITS);
        $this->actingAs($u)->get(route('companystock.item', ['company' => $this->co->id, 'item' => $this->key(12)]))->assertOk()->assertSee('الحدَّ الأدنى المكتوب')->assertSee('حفظ الحدّ');
        $u->role->forceFill(['flags' => [AskPolicy::FLAG => 1] + (array) $u->role->flags])->save();
        $told = AskTools::run('hub_stock_cover', ['item' => 'راكد'], $u->fresh());
        $this->assertTrue($told['ok'], (string) $told['error'] . $told['note']);
        $told = $told['rows'][0];
        $this->assertSame('6', $told['suggested_quantity']);
        $this->assertStringContainsString('الأساس: الحدُّ الأدنى المكتوب للصنف', $told['why']);
        $this->assertStringContainsString('والحدُّ الأدنى 10', $told['why']);

        $a = AuditEntry::query()->where('action', StockMinimums::SET)->orderBy('id')->get();
        $this->assertCount(2, $a);
        // وما في الطريق يُحسب: طُلبت عشرٌ فلا حاجة
        $this->purchase('2026-12-20', '2027-01-05', [[12, '10', '0']]);
        $this->assertSame(['idle', '10', null, null], $this->row(12));
        // والفارغُ يمحوه
        $this->write(12, '')->assertRedirect();
        $this->assertNull($this->row(12)[1]);
    }

    public function test_والحدُّ_لا_يمحو_لماذا_لا_معدّلَ_في_الأداة_والقائمة_والتقرير(): void
    {
        $this->order('2026-12-30', [[12, '1', ['quantity' => '3', 'uom_odoo_id' => 9]]]);
        $this->item(13, 'ثالثٌ لم يُبع');
        $this->stock(13, '1');
        $this->write(12, '10');
        $this->write(13, '10');
        $u = $this->reader([$this->co->id], self::EDITS);
        $rows = StockBook::forReader($u, $this->co->id)->rows();
        [$mixed, $none] = [$rows[$this->key(12)], $rows[$this->key(13)]];
        $this->assertSame(['reorder', false, null, 'reorder', true, StockBook::NO_SALES], [$mixed['state'], $mixed['no_sales'], $mixed['sold'], $none['state'], $none['no_sales'], $none['rate_why']]);
        $this->assertStringContainsString('وحدةُ القياس', $mixed['rate_why']);
        $this->assertSame([true, null], [$rows[$this->key(11)]['rate'] !== null, $rows[$this->key(11)]['rate_why']]);
        $this->actingAs($u)->get(route('companystock.index', ['company' => $this->co->id, 'state' => 'reorder']))->assertOk()->assertSee($mixed['rate_why'])->assertSee(StockBook::NO_SALES);

        $u->role->forceFill(['flags' => [AskPolicy::FLAG => 1] + (array) $u->role->flags])->save();
        $say = fn (string $item) => AskTools::run('hub_stock_cover', ['item' => $item], $u->fresh())['rows'][0];
        $this->assertStringContainsString('ومعدّلُ البيع غيرُ معلوم: وحدةُ القياس', $say('راكد')['why']);
        $this->assertNull($say('راكد')['sold']);
        $this->assertSame('0 في 90 يوماً', $say('ثالث')['sold']);
    }

    public function test_وما_طُلب_من_المورّد_إن_جُهل_فلا_اقتراح(): void
    {
        $this->write(12, '10');
        $this->assertSame(['idle', '10', null, null], $this->row(12, ['fin' => ['v' => 1], 'stock' => ['v' => 1]]));
    }

    public function test_لا_يكتبه_من_لا_يعدّل_ولا_لشركةٍ_أخرى_ولا_رقماً_فاسداً(): void
    {
        $this->write(12, '10', ['stock' => ['v' => 1], 'fin' => ['v' => 1], 'purchases' => ['v' => 1]])->assertForbidden();
        $this->write(12, '-3')->assertSessionHasErrors('minimum');
        $this->write(99, '3')->assertNotFound();
        $other = $this->company('شركة باء');
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $other->id, true, 'تجربة');
        $s2 = $this->source($other, 'KWD', 2);
        $this->synced($s2);
        $this->supplied($s2);
        $r = $this->actingAs($this->reader([$other->id], self::EDITS))->post(route('companystock.minimum'), ['company' => $this->co->id, 'item' => $this->key(12), 'minimum' => '5']);
        $this->assertContains($r->status(), [403, 404]);
        CompanyFeatures::set($this->owner, 'sources.odoo_supply', $this->co->id, false, 'إيقاف');
        $this->assertContains($this->write(12, '5')->status(), [403, 404]);
        $this->assertSame(0, DB::table('stock_minimums')->count());
    }

    public function test_وقبل_الهجرة_الشاشةُ_كما_كانت(): void
    {
        $m = require database_path('migrations/2027_01_10_000102_create_stock_minimums_table.php');
        $m->down();
        SchemaCache::flush();
        $this->assertSame(['idle', null, null, null], $this->row(12));
        $this->actingAs($this->reader([$this->co->id], self::EDITS))->get(route('companystock.item', ['company' => $this->co->id, 'item' => $this->key(12)]))->assertOk()->assertDontSee('حفظ الحدّ');
        $m->up();
        SchemaCache::flush();
    }
}
