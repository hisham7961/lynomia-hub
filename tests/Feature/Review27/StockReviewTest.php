<?php

namespace Tests\Feature\Review27;

use App\Models\Setting;
use App\Support\Metrics\Commerce\StockBook;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّةٌ لدفعة 5r: الحدُّ الأدنى للصنف (C-033) */
class StockReviewTest extends TestCase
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
        $this->stock(11, '4');
    }

    public function test_صنفٌ_يُباع_بوحدةٍ_لا_تُعرف_يقول_عنه_الحدُّ_الأدنى_لا_بيعَ_في_تسعين_يوماً(): void
    {
        // بيع أمس بوحدةٍ لا معاملَ لها: البيعُ غيرُ معلوم، لا معدوم
        $this->order('2026-12-30', [[11, '1', ['quantity' => '3', 'uom_odoo_id' => 9]]]);
        $u = $this->reader([$this->co->id], self::EDITS);
        $key = "p:{$this->src->connection_id}:11";
        $page = fn () => (string) $this->actingAs($u)->get(route('companystock.item', ['company' => $this->co->id, 'item' => $key]))->assertOk()->getContent();
        $this->assertSame('unknown', StockBook::forReader($u, $this->co->id)->rows()[$key]['state']);
        $this->assertStringNotContainsString('لا بيعَ في آخر 90 يوماً', $page(), 'قبل الحدّ: يقول السببَ الحقيقيّ');

        $this->post(route('companystock.minimum'), ['company' => $this->co->id, 'item' => $key, 'minimum' => '10'])->assertRedirect()->assertSessionHas('ok');
        $this->assertStringNotContainsString('لا بيعَ في آخر 90 يوماً', $page(), 'وبعده يقول إنه لم يُبع، وقد بيع أمس');
    }

    public function test_صنفٌ_لم_يُبع_منه_شيءٌ_يصير_بيعُه_غيرَ_معلومٍ_متى_كُتب_له_حدّ(): void
    {
        $this->order('2026-08-01', [[11, '1', ['quantity' => '5']]]);
        $u = $this->reader([$this->co->id], self::EDITS);
        $key = "p:{$this->src->connection_id}:11";
        $sold = fn () => preg_match('~<dt>بيع في \d+ يوماً</dt><dd>\s*(.*?)\s*</dd>~su', (string) $this->actingAs($u)->get(route('companystock.item', ['company' => $this->co->id, 'item' => $key]))->assertOk()->getContent(), $m) ? $m[1] : null;
        $this->assertSame('0', $sold());
        $this->post(route('companystock.minimum'), ['company' => $this->co->id, 'item' => $key, 'minimum' => '10'])->assertRedirect()->assertSessionHas('ok');
        $this->assertSame('0', $sold());
    }
}
