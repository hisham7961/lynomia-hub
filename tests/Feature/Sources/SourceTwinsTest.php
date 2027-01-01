<?php

namespace Tests\Feature\Sources;

use App\Models\Company;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use App\Support\Sources\SourceQuality;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** A-036: المكرّرُ والناقصُ والقديمُ في المستورد يظهر في مركز الجودة نفسِه، ولا تعرف شركةٌ بصنفِ غيرها */
class SourceTwinsTest extends TestCase
{
    use MirrorFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMirror();
        $this->travelTo('2026-12-31 09:00');
        foreach ([11 => 'عطر العود', 12 => 'عطر العود القديم', 13 => 'كريم'] as $id => $name) $this->item($id, $name);
        DB::table('odoo_products')->whereIn('odoo_id', [11, 12])->update(['default_code' => 'P-1']);
        DB::table('odoo_products')->where('odoo_id', 13)->update(['default_code' => 'P-3']);
        $this->order('2026-12-10', [[11, '50']]);
    }

    /** @return array<string, array<string, mixed>> */
    private function parts(?string $company = null): array
    {
        return array_column(SourceQuality::rows($this->owner, $company ?? (string) $this->co->id), null, 'key');
    }

    public function test_رمزٌ_على_صنفين_ومستندٌ_بلا_بنود(): void
    {
        $this->assertSame('ok', $this->parts()['products']['tone'], 'الثاني لم تتعامل به الشركة');
        $this->order('2026-12-12', [[12, '30']]);
        $p = $this->parts()['products'];
        $this->assertSame(['wn', 'فيه رموزٌ مكرّرة'], [$p['tone'], $p['state']]);
        $this->assertStringContainsString('«عطر العود»، «عطر العود القديم»', $p['gaps'][0]);
        $this->assertCount(1, $p['gaps']);
        // مؤرشفٌ لا يُعدّ مكرّراً
        DB::table('odoo_products')->where('odoo_id', 12)->update(['active' => false]);
        $this->assertSame([], $this->parts()['products']['gaps']);

        $this->assertSame([], $this->parts()['orders']['gaps']);
        $id = $this->order('2026-12-15', [[13, '20']], ['name' => 'S-77', 'amount_untaxed' => '20']);
        DB::table('odoo_sales_order_lines')->where('order_id', $id)->delete();
        $this->assertStringContainsString('طلب واحد، منها S-77', $this->parts()['orders']['gaps'][0]);
        $this->assertSame([], $this->parts()['invoices']['gaps']);
    }

    public function test_يظهر_في_مركز_الجودة_ومعه_القديم(): void
    {
        $this->order('2026-12-12', [[12, '30']]);
        $url = route('quality.index', ['tab' => 'data']);
        $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('المستورد من أودو')->assertSee('فيه رموزٌ مكرّرة')->assertSee(route('sources.quality', ['company' => (string) $this->co->id]));
        $this->get(route('sources.quality', ['company' => (string) $this->co->id]))->assertOk()->assertSee('عطر العود القديم');
        DB::table('odoo_products')->where('odoo_id', 12)->update(['removed_at' => now()]);
        $this->get($url)->assertOk()->assertDontSee('فيه رموزٌ مكرّرة');
        DB::table('odoo_sync_cursors')->update(['complete_through_utc' => '2026-12-30 01:00:00']);
        $this->get($url)->assertOk()->assertSee('توقّف التحديث');
    }

    public function test_صنفُ_شركةٍ_أخرى_في_الحساب_نفسِه_لا_يُذكر(): void
    {
        $far = Company::create(['name_ar' => 'باء']);
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, (string) $far->id, true, 'تجربة');
        $s = $this->source($far, 'KWD', 2, (string) $this->src->connection_id);
        $this->order('2026-12-12', [[12, '30']], [], $s);
        $this->assertSame([], $this->parts()['products']['gaps']);
        $mine = $this->reader([(string) $this->co->id]);
        $this->assertStringNotContainsString('القديم', (string) $this->actingAs($mine)->get(route('sources.quality'))->assertOk()->getContent());
    }
}
