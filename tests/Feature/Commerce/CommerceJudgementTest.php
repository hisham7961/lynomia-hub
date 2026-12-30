<?php

namespace Tests\Feature\Commerce;

use App\Models\AiProposal;
use App\Models\Setting;
use App\Support\Ai\Ask\Tools\StockCoverTool;
use App\Support\Insights\Commerce\CaseWatch;
use App\Support\Insights\Commerce\CustomersScreen;
use App\Support\Insights\Commerce\CustomerWatch;
use App\Support\Insights\Commerce\StockWatch;
use App\Support\Metrics\Commerce\CommerceSettings;
use App\Support\Metrics\Commerce\Coverage;
use App\Support\Metrics\Commerce\CustomerBook;
use App\Support\Metrics\Commerce\ProductClasses;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** ما كشفته المراجعة: متى يُحكم، وبماذا، ولمن. كلُّ اختبارٍ منها حالةٌ كان الحكمُ فيها واثقاً وخطأ */
class CommerceJudgementTest extends TestCase
{
    use MirrorFixture;

    private const ALL = ['fin' => ['v' => 1], 'clients' => ['v' => 1], 'stock' => ['v' => 1], 'purchases' => ['v' => 1], 'suppliers' => ['v' => 1], 'tasks' => ['v' => 1, 'a' => 1, 'e' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:25', config('app.timezone')));
        $this->bootMirror();
        $this->supplied();
        $this->set('commerce.lead_days', '30');
        $this->item(11, 'كريم الشمس');
        $this->customer(7, 'صيدليةُ الواحة');
    }

    private function set(string $k, string $v): void
    {
        Setting::updateOrCreate(['key' => $k], ['value' => $v]);
        Cache::forget('settings:all');
    }

    /** ٢ كلَّ يوم */
    private function selling(int $id = 11, string $price = '1'): void
    {
        $this->order('2026-08-01', [[$id, '1', ['quantity' => '5']]], ['partner_odoo_id' => 9]);
        $this->order('2026-12-01', [[$id, $price, ['quantity' => '180']]], ['partner_odoo_id' => 9]);
    }

    private function row(int $id = 11): array
    {
        return StockBook::forCompany($this->co->id)->rows()["p:{$this->src->connection_id}:{$id}"];
    }

    private function on(CaseWatch $w, bool $on = true): CaseWatch
    {
        CompanyFeatures::set($this->owner, $w->feature(), $this->co->id, $on, 'تجربة');

        return $w;
    }

    /** @return list<string> */
    private function open(string $domain): array
    {
        return DB::table('alert_instances')->where('domain', $domain)->where('status', '!=', 'resolved')->orderBy('id')->pluck('title')->all();
    }

    public function test_ما_في_الطريق_توريدٌ_إن_كفى_حتى_نهاية_المهلة(): void
    {
        $this->selling();
        $this->stock(11, '14');                                                     // ٧ أيّام، والمهلةُ ٣٠
        $this->purchase('2026-12-25', '2027-01-02', [[11, '2', '0']]);              // حبّتان تصلان بعد يومين: يومٌ واحد
        $this->assertSame(['short', '2027-01-02'], [$this->row()['state'], $this->row()['arrives']]);
        $this->purchase('2026-12-25', '2027-01-05', [[11, '200', '0']]);            // تصل قبل النفاد وتكفي
        $this->assertSame(['ok', null], [$this->row()['state'], $this->row()['suggest']]);
    }

    public function test_ما_يصل_بعد_النفاد_لا_يمنعه(): void
    {
        $this->selling();
        $this->stock(11, '14');
        $this->purchase('2026-12-25', '2027-01-20', [[11, '500', '0']]);
        $r = $this->row();
        $this->assertSame(['short', null, 'ما في الطريق يكفي، لكنه يصل بعد أن ينفد'], [$r['state'], $r['suggest'], $r['suggest_why']]);
        DB::table('odoo_purchase_order_lines')->update(['planned_day' => '2026-12-28']);
        $r = $this->row();
        $this->assertSame(['short', true, null, 'ما في الطريق يكفي، لكن موعدَه فات ولم يصل'], [$r['state'], $r['late'], $r['suggest'], $r['suggest_why']]);
    }

    public function test_يومُ_النفاد_من_يوم_الرصيد(): void
    {
        $this->selling();
        $this->stock(11, '40');                                                     // عشرون يوماً من يوم القراءة
        $this->supplied(null, '2026-12-26 20:59:59');
        $this->assertSame([20, '2027-01-15'], [$this->row()['cover'], $this->row()['runs_out']]);
    }

    public function test_قبل_اكتمال_الأطراف_لا_يُحكم_على_عميل(): void
    {
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[11, '5000']]);
        $w = $this->on(new CustomerWatch());
        DB::table('odoo_sync_cursors')->where('entity', 'partners')->update(['first_completed_at' => null]);
        $b = CustomerBook::forCompany($this->co->id);
        $this->assertSame(['never_synced', null, 'never_synced', []], [$b->segments()['state'], $b->segments()['total'], $b->lapsed()['state'], $b->lapsed()['rows']]);
        $this->assertStringContainsString('أسماءُ العملاء وفروعُهم', (string) $b->segments()['reason']);
        $this->assertSame('unknown', $w->check($this->co->id)['outcome']);
        $this->actingAs($this->owner)->get(route('companycustomers.index', ['company' => $this->co->id]))->assertOk()->assertSee('أسماءُ العملاء وفروعُهم');
        DB::table('odoo_sync_cursors')->where('entity', 'partners')->update(['first_completed_at' => now()]);
        $this->assertSame(1, $w->check($this->co->id)['raised']);
    }

    public function test_صاحبُ_الاشتراك_الجاري_ليس_متوقّفاً_ولا_خاملاً_ومجموعُ_الشرائح_باقٍ(): void
    {
        foreach (['2026-02-02', '2026-02-12', '2026-02-22', '2026-03-01'] as $d) $this->order($d, [[11, '5000']]);
        $k = "c:{$this->src->connection_id}:7";
        $before = CustomerBook::forCompany($this->co->id);
        $this->assertSame(['at_risk', [$k], 0], [$before->segments()['members'][$k]['segment'], array_keys($before->lapsed()['rows']), $before->lapsed()['subscribed']]);

        $sub = $this->subscription('100', ['order_day' => '2026-02-01']);
        $b = CustomerBook::forCompany($this->co->id);
        $this->assertSame(['subscribed', [], 1], [$b->segments()['members'][$k]['segment'], $b->lapsed()['rows'], $b->lapsed()['subscribed']]);
        $this->assertSame(['20000.000', '20000.000'], [$b->segments()['total'], collect($b->segments()['segments'])->firstWhere('key', 'subscribed')['amount']]);
        $u = $this->reader([$this->co->id], self::ALL);
        $this->assertSame(1, CustomersScreen::page($u, $this->co->id, CustomerBook::SUBSCRIBED, 1)['rows']->total());
        $this->actingAs($u)->get(route('companycustomers.index'))->assertOk()->assertSee('مشتركون')->assertSee('1 طال صمتُهم ولهم اشتراكٌ جارٍ');

        DB::table('odoo_sales_orders')->where('id', $sub)->update(['subscription_state' => '6_churn']);
        $this->assertSame([$k], array_keys(CustomerBook::forCompany($this->co->id)->lapsed()['rows']));
    }

    public function test_بلا_منتجٍ_يُذكر_مبلغُه_خارجَ_الفئات(): void
    {
        $this->order('2026-12-01', [[null, '900'], [11, '80'], [12, '20']]);
        $c = ProductClasses::forCompany($this->co->id);
        $this->assertSame(['100.000', '900.000', 2], [$c['total'], $c['unnamed'], count($c['entries'])]);
        $this->actingAs($this->reader([$this->co->id], self::ALL))->get(route('companysales.classes', ['company' => $this->co->id]))->assertOk()
            ->assertSeeText('وبيع 900.000 د.ك في بنودٍ بلا منتج')->assertSee('100.000');
    }

    public function test_قيمةٌ_غيرُ_رقميّةٍ_ترجع_إلى_الافتراض_المعلن(): void
    {
        foreach (['commerce.abc_a', 'commerce.abc_b', 'commerce.safety_days', 'commerce.order_days'] as $k) $this->set($k, 'ثمانون');
        $this->assertSame([[80, 15], 7, 30], [CommerceSettings::abc(), CommerceSettings::safetyDays(), CommerceSettings::orderDays()]);
        $this->set('commerce.safety_days', '١٢');
        $this->set('commerce.abc_a', '');
        $this->assertSame([12, 80], [CommerceSettings::safetyDays(), CommerceSettings::abc()[0]]);
        $this->set('commerce.safety_days', '0');
        $this->assertSame(0, CommerceSettings::safetyDays(), 'الصفرُ رقمٌ مقصود');
    }

    public function test_الامتلاءُ_يُخلي_الأدنى_ولا_يتأرجح(): void
    {
        for ($i = 21; $i <= 31; $i++) {
            $this->item($i, "صنف {$i}");
            $this->selling($i, (string) (1000 - $i));                              // ٢١ الأعلى مبيعاً و٣١ الأدنى
        }
        $w = $this->on(new StockWatch());
        $this->assertSame([10, 10, 0], array_values(array_diff_key($w->check($this->co->id), ['outcome' => 1])));
        $this->assertSame([10, 0, 0], array_values(array_diff_key($w->check($this->co->id), ['outcome' => 1])), 'لا تبديلَ بلا تغيّر');
        $this->selling(11, '90000');
        $this->assertSame([10, 1, 1], array_values(array_diff_key($w->check($this->co->id), ['outcome' => 1])));
        $this->assertContains('نفد «كريم الشمس»', $this->open($w->domain()));
        $this->assertNotContains('نفد «صنف 30»', $this->open($w->domain()));
        $this->assertSame([10, 0, 0], array_values(array_diff_key($w->check($this->co->id), ['outcome' => 1])));
    }

    public function test_المرفوضُ_لا_يعود_بالإطفاء_والتشغيل_ويعود_بعد_التعافي(): void
    {
        $this->selling();
        $w = $this->on(new StockWatch());
        $w->check($this->co->id);
        $p = AiProposal::query()->where('status', 'open')->sole();
        $this->actingAs($this->owner)->post(route('ai.proposals.reject', $p->id))->assertSessionHasErrors('reason');
        $this->assertSame('open', $p->fresh()->status);
        $this->actingAs($this->owner)->post(route('ai.proposals.reject', $p->id), ['reason' => 'أُوقف الصنف'])->assertSessionHas('ok');

        $this->on($w, false);
        $w->check($this->co->id);
        $this->assertSame([], $this->open($w->domain()));
        $this->travel(8)->days();
        foreach (['2027-01-07 20:59:59'] as $t) {
            $this->synced($this->src, $t);
            $this->supplied(null, $t);
        }
        $this->on($w);
        $w->check($this->co->id);
        $this->assertCount(1, $this->open($w->domain()));
        $this->assertSame(0, AiProposal::query()->where('status', 'open')->count(), 'الحالةُ نفسُها رُفضت ولم تتعافَ');

        $this->stock(11, '900');                                                   // تعافى
        $w->check($this->co->id);
        DB::table('odoo_stock_levels')->delete();                                  // ثم نفد من جديد
        $this->travel(8)->days();
        $this->synced($this->src, '2027-01-15 20:59:59');
        $this->supplied(null, '2027-01-15 20:59:59');
        $w->check($this->co->id);
        $this->assertSame(1, AiProposal::query()->where('status', 'open')->count(), 'خبرٌ جديد');
    }

    public function test_الحجبُ_بالحقل_يحكم_المخزونَ_والعملاءَ_والمورّدين_كلٌّ_بحقله(): void
    {
        $u = fn (array $hide) => $this->reader([$this->co->id], self::ALL, ['field_rules' => $hide]);
        $see = fn ($x) => [MirrorScope::seesCustomers($x), MirrorScope::areaCompanies('stock', $x) !== [], MirrorScope::seesVendors($x)];
        $this->assertSame([true, true, true], $see($u([])));
        $this->assertSame([false, true, true], $see($u(['clients' => ['name' => 'hide']])));
        $this->assertSame([true, false, true], $see($u(['stock' => ['qty' => 'hide']])));
        $this->assertSame([true, true, false], $see($u(['suppliers' => ['name' => 'hide']])));
    }

    public function test_ما_لا_تراه_الأرقامُ_مكتوبٌ_في_الجوال_والأداة(): void
    {
        $this->selling();
        $this->stock(11, '14');
        $u = $this->reader([$this->co->id], self::ALL);
        $r = (new StockCoverTool())->run($u, []);
        $this->assertStringContainsString(Coverage::RETURNS, $r->note);
        $this->assertStringContainsString(StockBook::UNITS, $r->note);
        // جوابٌ لم يحمل المشترياتِ يبقى لمن لا يراها، وما حملها أو جُهل أمرُه لا
        $no = $this->reader([$this->co->id], array_diff_key(self::ALL, ['purchases' => 1]));
        $t = new StockCoverTool();
        $this->assertSame([true, false, false, true], [$t->stillVisible($no, ['companies' => [$this->co->id], 'purchases' => false]), $t->stillVisible($no, ['companies' => [$this->co->id], 'purchases' => true]),
            $t->stillVisible($no, ['companies' => [$this->co->id]]), $t->stillVisible($u, ['companies' => [$this->co->id], 'purchases' => true])]);
    }
}
