<?php

namespace Tests\Feature\Commerce;

use App\Models\Setting;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** الشاشتان: كلُّ عددٍ يُفتح إلى سجلاته، والأسماءُ لمن يراها، والرابطُ بين المخزون والمبيعات بالاتّجاهين */
class CommerceScreensTest extends TestCase
{
    use MirrorFixture;

    private const ALL = ['fin' => ['v' => 1], 'clients' => ['v' => 1], 'stock' => ['v' => 1], 'purchases' => ['v' => 1], 'suppliers' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:25', config('app.timezone')));
        $this->bootMirror();
        $this->supplied();
        Setting::updateOrCreate(['key' => 'commerce.lead_days'], ['value' => '10']);
        Cache::forget('settings:all');
        $this->item(11, 'كريم الشمس');
        $this->customer(7, 'صيدليةُ الواحة');
        $this->customer(501, 'مورّدُ الخليج');
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[11, '5000', ['quantity' => '45']]]);
        $this->stock(11, '6');
        $this->purchase('2026-12-20', '2027-01-15', [[11, '30', '0']], ['name' => 'PO-نموذج']);
    }

    private function key(int $id, string $kind = 'p'): string
    {
        return "{$kind}:{$this->src->connection_id}:{$id}";
    }

    public function test_شاشةُ_المخزون_وصنفُها_وسجلاتُه_والعودةُ_إلى_المبيعات(): void
    {
        $u = $this->reader([$this->co->id], self::ALL);
        $item = route('companystock.item', ['company' => $this->co->id, 'item' => $this->key(11)]);
        $this->actingAs($u)->get(route('companystock.index'))->assertOk()->assertSee('يحتاج قراراً: صنف واحد')->assertSee('كريم الشمس')->assertSee('ينفد قبل وصول التوريد')->assertSee($item);
        $sales = route('companysales.evidence', ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2026-10-02', 'to' => '2026-12-30', 'by' => 'product', 'group' => $this->key(11)]);
        $page = $this->get($item)->assertOk()->assertSee('PO-نموذج')->assertSee('مورّدُ الخليج')->assertSee('رفّ 8')->assertSee('180');
        $page->assertSee($sales);
        $this->get($sales)->assertOk()->assertSee('20,000.000');
        $this->get(route('companysales.index', ['company' => $this->co->id, 'period' => 'custom', 'from' => '2026-10-01', 'to' => '2026-11-30', 'by' => 'product']))->assertOk()->assertSee($item)
            ->assertSee(route('companysales.classes', ['company' => $this->co->id]));
        $this->get(route('companysales.classes', ['company' => $this->co->id, 'class' => 'A']))->assertOk()->assertSee('كريم الشمس')->assertSee($item)->assertSee('20,000.000');
        $this->get(route('companystock.index', ['state' => 'ok']))->assertOk()->assertSee('لا صنفَ في هذه الحال');
        $this->get(route('companystock.item', ['item' => $this->key(99)]))->assertNotFound();
    }

    public function test_المورّدُ_والعميلُ_لمن_يرى_الأسماء(): void
    {
        $u = $this->reader([$this->co->id], array_diff_key(self::ALL, ['clients' => 1]));
        // اسمُ المورّد يتبع الموردين لا العملاء: يراه هذا الحسابُ، ولا يراه من بلا الوحدة أو حُجب عنه حقلُها أو حقلُ المورّد
        $item = route('companystock.item', ['item' => $this->key(11)]);
        $this->actingAs($u)->get($item)->assertOk()->assertSee('PO-نموذج')->assertSee('مورّدُ الخليج');
        foreach ([[array_diff_key(self::ALL, ['suppliers' => 1]), []], [self::ALL, ['suppliers' => ['name' => 'hide']]], [self::ALL, ['purchases' => ['supplierId' => 'hide']]]] as [$can, $hide]) {
            $this->actingAs($this->reader([$this->co->id], $can, ['field_rules' => $hide]))->get($item)->assertOk()->assertSee('PO-نموذج')->assertDontSee('مورّدُ الخليج');
        }
        $this->actingAs($u);
        $this->get(route('companycustomers.index'))->assertOk()->assertSee('1 توقّفوا عن الشراء بعد انتظام')->assertDontSee('الواحة')->assertSee('أسماءُ العملاء محجوبة');
        $this->get(route('companycustomers.records', ['list' => 'lapsed']))->assertNotFound();
        $this->get(route('companycustomers.records', ['list' => 'champions']))->assertNotFound();
        $hide = $this->reader([$this->co->id], self::ALL, ['field_rules' => ['fin' => ['partner' => 'hide']]]);
        $this->actingAs($hide)->get(route('companycustomers.index'))->assertOk()->assertDontSee('الواحة');
    }

    public function test_شاشةُ_العملاء_وقوائمُها_ومستنداتُها(): void
    {
        $this->subscription('90.500', ['starts_day' => '2026-12-05', 'ends_day' => '2027-01-20', 'name' => 'SUB-1', 'partner_odoo_id' => 8]);
        $u = $this->reader([$this->co->id], self::ALL);
        $evidence = route('companysales.evidence', ['company' => $this->co->id, 'metric' => 'sales.confirmed', 'from' => '2024-12-31', 'to' => '2026-12-30', 'by' => 'customer', 'group' => $this->key(7, 'c')]);
        $this->actingAs($u)->get(route('companycustomers.index'))->assertOk()->assertSee('صيدليةُ الواحة')->assertSee($evidence)->assertSee('اشتراكات أودو شهرياً')->assertSee('90.500')->assertDontSee('الإيراد المتكرر</');
        $this->get($evidence)->assertOk()->assertSee('20,000.000');
        $this->get(route('companycustomers.records', ['list' => 'lapsed']))->assertOk()->assertSee('صيدليةُ الواحة')->assertSee('2026-11-01');
        $this->get(route('companycustomers.records', ['list' => 'subs_renewing']))->assertOk()->assertSee('SUB-1')->assertSee('90.500');
        $this->get(route('companycustomers.records', ['list' => 'x']))->assertNotFound();
        $this->get(route('companycustomers.records', ['list' => ['x']]))->assertNotFound();
    }

    public function test_العزل_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وحسابان_وقدرةٌ_مطفأة(): void
    {
        $other = $this->company('شركة باء');
        $s2 = $this->source($other, 'KWD');
        $this->synced($s2);
        $this->supplied($s2);
        $this->item(11, 'صنفُ باء', true, $s2);
        $this->customer(7, 'عميلُ باء', null, $s2);
        $this->stock(11, '3', '0', 8, $s2);
        $u = $this->reader([$other->id], self::ALL);
        foreach (['companystock.index', 'companycustomers.index', 'companysales.classes'] as $r) $this->actingAs($u)->get(route($r, ['company' => $this->co->id]))->assertNotFound();
        $this->get(route('companystock.item', ['company' => $other->id, 'item' => $this->key(11)]))->assertNotFound();
        $this->get(route('companycustomers.records', ['company' => $this->co->id, 'list' => 'lapsed']))->assertNotFound();
        $this->get(route('companystock.index', ['state' => 'all']))->assertOk()->assertSee('صنفُ باء')->assertDontSee('كريم الشمس');
        $this->get(route('companycustomers.index'))->assertOk()->assertDontSee('الواحة');

        $this->actingAs($this->reader([$this->co->id], ['fin' => ['v' => 1]]))->get(route('companystock.index'))->assertForbidden();
        $this->actingAs($this->reader([$this->co->id], ['stock' => ['v' => 1], 'clients' => ['v' => 1]]))->get(route('companycustomers.index'))->assertForbidden();
        $this->actingAs($this->reader([$this->co->id], ['stock' => ['v' => 1]]))->get(route('companystock.index'))->assertForbidden();

        CompanyFeatures::set($this->owner, 'sources.odoo_supply', $this->co->id, false, 'إيقاف');
        $mine = $this->reader([$this->co->id], self::ALL);
        $this->actingAs($mine)->get(route('companystock.index'))->assertOk()->assertSee('لم يُفعَّل مخزونُ أودو')->assertDontSee('كريم الشمس');
        $this->get(route('companysales.index', ['company' => $this->co->id, 'by' => 'product']))->assertOk()->assertDontSee('/company-stock');
        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        $this->get(route('companycustomers.index'))->assertOk()->assertDontSee('الواحة')->assertSee('لم تُفعَّل أرقامُ المبيعات');
    }

    public function test_مشترياتٌ_غيرُ_معلومةٍ_لا_يُحكم_معها_بالنفاد(): void
    {
        DB::table('odoo_sync_cursors')->where('entity', 'purchases@1')->delete();
        $u = $this->reader([$this->co->id], self::ALL);
        $this->actingAs($u)->get(route('companystock.index'))->assertOk()->assertSee('ما طُلب من المورّدين غيرُ معلوم')->assertSee('لا صنفَ يحتاج قراراً الآن');
        $this->get(route('companystock.index', ['state' => 'unknown']))->assertOk()->assertSee('ما طُلب من المورّد غيرُ معلوم')->assertDontSee('اطلب نحو');
    }
}
