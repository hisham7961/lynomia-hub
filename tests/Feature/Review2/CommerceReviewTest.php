<?php

namespace Tests\Feature\Review2;

use App\Models\Setting;
use App\Support\Insights\Commerce\CustomerWatch;
use App\Support\Insights\Commerce\StockWatch;
use App\Support\Metrics\Commerce\CustomerBook;
use App\Support\Metrics\Commerce\ProductClasses;
use App\Support\Metrics\Commerce\StockBook;
use App\Support\Metrics\Commerce\Subscriptions;
use App\Support\Metrics\SalesMetrics;
use App\Support\Platform\CompanyFeatures;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** مراجعةٌ مستقلّةٌ للعملاء والأصناف والمخزون: كلُّ اختبارٍ هنا يسقط على v2.637.0، ورقمُه محسوبٌ على الورق في متنه */
class CommerceReviewTest extends TestCase
{
    use MirrorFixture;

    private const ALL = ['fin' => ['v' => 1], 'clients' => ['v' => 1], 'stock' => ['v' => 1], 'purchases' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:25', config('app.timezone')));
        $this->bootMirror();
        $this->supplied();
        $this->set('commerce.lead_days', '30');
        foreach ([new StockWatch(), new CustomerWatch()] as $w) CompanyFeatures::set($this->owner, $w->feature(), $this->co->id, true, 'تجربة');
        $this->item(11, 'كريم الشمس');
        $this->customer(7, 'صيدليةُ الواحة');
    }

    private function set(string $k, string $v): void
    {
        Setting::updateOrCreate(['key' => $k], ['value' => $v]);
        Cache::forget('settings:all');
    }

    /** يُباع منذ قبل التسعين، و`$total` في التسعين */
    private function selling(int $id, string $total, string $price = '1'): void
    {
        $this->order('2026-08-01', [[$id, '1', ['quantity' => '5']]], ['partner_odoo_id' => 9]);
        $this->order('2026-12-01', [[$id, $price, ['quantity' => $total]]], ['partner_odoo_id' => 9]);
    }

    private function row(int $id = 11): array
    {
        return StockBook::forCompany($this->co->id)->rows()["p:{$this->src->connection_id}:{$id}"];
    }

    /** @return list<string> */
    private function open(string $domain): array
    {
        return DB::table('alert_instances')->where('domain', $domain)->where('status', '!=', 'resolved')->orderBy('id')->pluck('title')->all();
    }

    // ── الراصد ──

    public function test_عشرةُ_تنبيهاتٍ_قائمةٍ_لا_تُسكت_نفادَ_الصنف_الأوّل_في_المبيعات(): void
    {
        for ($i = 21; $i <= 30; $i++) {
            $this->item($i, "صنفٌ صغير {$i}");
            $this->selling($i, '90', '10');
        }
        $w = new StockWatch();
        $this->assertSame(10, $w->check($this->co->id)['raised']);

        $this->travel(1)->days();
        $this->synced($this->src, '2027-01-01 20:59:59');
        $this->supplied(null, '2027-01-01 20:59:59');
        $this->selling(11, '900', '99000');   // ٩٩٪ من مبيعات الشركة، ورصيدُه صفر
        $this->assertSame(['ok', 'out'], [$w->check($this->co->id)['outcome'], $this->row()['state']]);
        $this->assertContains('نفد «كريم الشمس»', $this->open('supply'), '«الأهمُّ أوّلاً» لا يصحّ إلا في أوّل تشغيل');
    }

    public function test_عملاءُ_رحلوا_ولن_يعودوا_لا_يُسكتون_الراصدَ_عن_عميلٍ_أكبر(): void
    {
        $this->set('commerce.abc_a', '99');
        $stop = function (int $customer, string $amount, array $days) {
            foreach ($days as $d) $this->order($d, [[99, $amount]], ['partner_odoo_id' => $customer]);
        };
        for ($c = 101; $c <= 110; $c++) $stop($c, '5000', ['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01']);
        $w = new CustomerWatch();
        $this->assertSame(10, $w->check($this->co->id)['raised']);
        DB::table('alert_instances')->where('domain', 'customers')->update(['status' => 'acknowledged', 'acknowledged_at' => now()]);

        // بعد تسعة أشهر: العشرةُ لم يعودوا (وأُقرّ بهم)، والأكبرُ توقّف الآن
        $this->travelTo(CarbonImmutable::parse('2027-09-30 08:25', config('app.timezone')));
        $this->synced($this->src, '2027-09-30 05:00:00');
        $stop(7, '90000', ['2027-07-01', '2027-07-11', '2027-07-21', '2027-07-31']);
        $this->assertSame('ok', $w->check($this->co->id)['outcome']);
        $first = array_slice(CustomerBook::forCompany($this->co->id)->lapsed()['rows'], 0, 1);
        $this->assertSame([["c:{$this->src->connection_id}:7"], true, 60], [array_keys($first), array_values($first)[0]['important'], array_values($first)[0]['silent']], 'هو الأوّلُ في الشاشة');
        $this->assertContains('توقّف عن الشراء «صيدليةُ الواحة»', $this->open('customers'), 'عشرُ خاناتٍ يشغلها من رحل حتى سنتين، فلا تنبيهَ بعدها لأحد');
    }

    public function test_حبّةٌ_واحدةٌ_في_الطريق_لا_تُخفي_نفاداً_قبل_التوريد(): void
    {
        $this->selling(11, '900');                                    // ١٠ كلَّ يوم
        $this->stock(11, '50');                                       // خمسةُ أيّام، والمهلةُ ٣٠
        $this->assertSame('short', $this->row()['state']);
        $this->purchase('2026-12-30', '2027-01-01', [[11, '1', '0']]);   // تصل غداً حبّة
        $r = $this->row();
        $this->assertSame('1', $r['incoming']);
        // ٥٠ + ١ تكفي خمسةَ أيّام، وطلبٌ جديدٌ يصل بعد ٣٠
        $this->assertSame('short', $r['state'], 'أوّلُ وصولٍ يُعدّ توريداً كافياً مهما صغر، فيسكت الراصد');
    }

    // ── الأرقام ──

    public function test_يومُ_النفاد_يُعدّ_من_يوم_الرصيد_لا_من_اليوم(): void
    {
        $this->order('2026-08-01', [[11, '1', ['quantity' => '5']]]);
        $this->order('2026-12-01', [[11, '1', ['quantity' => '180']]]);     // ٢ كلَّ يوم
        $this->stock(11, '40');
        $this->supplied(null, '2026-12-20 20:59:59');                       // آخرُ قراءةٍ للرصيد نهايةُ ٢٠/١٢
        $r = $this->row();
        $this->assertSame(20, $r['cover']);
        $this->assertSame('2027-01-09', $r['runs_out'], '٤٠ حبّةً نهايةَ ٢٠/١٢ على ٢ كلَّ يوم تنتهي في ٩/١، لا بعد عشرين يوماً من اليوم');
    }

    public function test_صنفٌ_قديمٌ_انقطع_بيعُه_ليس_جديداً(): void
    {
        $this->order('2026-05-01', [[11, '1', ['quantity' => '5']]]);       // قبل ٢٤٤ يوماً
        $this->order('2026-12-11', [[11, '1', ['quantity' => '90']]]);      // قبل عشرين
        $this->stock(11, '60');
        // ٩٠ حبّةً في آخر تسعين يوماً = ١ كلَّ يوم، فالستّون تكفي ستّين
        $r = $this->row();
        $this->assertSame(['1', 60], [$r['rate'], $r['cover']], 'قُسمت على عشرين يوماً فصار المعدّلُ ٤٫٥ والاقتراحُ مضاعَفاً');
    }

    public function test_المرتجعُ_لا_يُطرح_والشاشاتُ_تقول_ذلك(): void
    {
        $this->order('2026-08-01', [[11, '1', ['quantity' => '5']]]);
        $this->order('2026-12-01', [[11, '18000', ['quantity' => '180']]]);
        $this->invoice('2026-12-05', '18000', [[11, '18000', ['quantity' => '180']]], ['move_type' => 'out_refund']);   // رُدّ كلُّه
        $this->stock(11, '200');
        $u = $this->reader([$this->co->id], self::ALL);
        $this->assertSame('2', $this->row()['rate'], 'صافي ما بيع صفرٌ، والمعدّلُ المعروض ٢ كلَّ يوم');
        $silent = [];
        foreach (['companystock.index' => [], 'companystock.item' => ['item' => "p:{$this->src->connection_id}:11"], 'companycustomers.index' => [], 'companysales.classes' => []] as $route => $x) {
            $html = $this->actingAs($u)->get(route($route, ['company' => $this->co->id] + $x))->assertOk()->getContent();
            if (! str_contains(html_entity_decode($html), 'المرتجع')) $silent[] = $route;
        }
        $this->assertSame([], $silent, 'تعريفُ المؤشّر يقول «لا تُطرح منه المرتجعات»، وهذه الشاشاتُ تسكت عنه');
    }

    public function test_صاحبُ_اشتراكٍ_جارٍ_ليس_مفقوداً(): void
    {
        $this->order('2026-02-01', [[11, '1200']], ['is_subscription' => true, 'subscription_state' => '3_progress', 'recurring_monthly' => '100', 'starts_day' => '2026-02-01', 'next_invoice_day' => '2027-01-01']);
        $this->assertSame(1, Subscriptions::forReader($this->reader([$this->co->id], self::ALL), $this->co->id)->summary()['counts']['active']);
        $m = CustomerBook::forCompany($this->co->id)->segments()['members']["c:{$this->src->connection_id}:7"];
        $this->assertNotSame('lost', $m['segment'], 'الشاشةُ نفسُها تعدّه «مفقوداً» في الشرائح و«جارياً» في الاشتراكات');
    }

    public function test_قبل_اكتمال_الأطراف_لا_يُعدّ_الفرعُ_عميلاً_بلا_إعلان(): void
    {
        // الأوامرُ اكتملت، والأطرافُ لم تكتمل بعد (كيانٌ لاحقٌ في الترتيب): فرعان لأصلٍ واحد
        $this->order('2026-12-01', [[11, '10']], ['partner_odoo_id' => 71]);
        $this->order('2026-12-02', [[11, '10']], ['partner_odoo_id' => 72]);
        // التجهيزةُ صارت تُتمّ الأطرافَ (المراقبةُ تشترطها)، فالحالُ المفحوصُ يُصنع هنا
        DB::table('odoo_sync_cursors')->where('entity', 'partners')->update(['first_completed_at' => null]);
        $this->assertFalse(DB::table('odoo_sync_cursors')->where('entity', 'partners')->whereNotNull('first_completed_at')->exists());
        $b = CustomerBook::forCompany($this->co->id);
        $s = $b->segments();
        $this->assertTrue($s['state'] !== 'ok' || $b->coverage->notes !== [], "عُرض {$s['customers']} عميلاً رقماً مؤكّداً ولم تُقرأ الأطرافُ ليُعرف أيُّهم فرع");
    }

    public function test_ما_لا_منتجَ_له_ليس_صنفاً_في_الفئة_أ(): void
    {
        $this->order('2026-12-01', [[null, '900'], [11, '80'], [12, '20']]);
        $c = ProductClasses::forCompany($this->co->id);
        $this->assertSame(['A', 'B'], [$c['entries']["p:{$this->src->connection_id}:11"]['class'], $c['entries']["p:{$this->src->connection_id}:12"]['class']],
            '٨٠ ثم ٢٠ من مئةٍ لها أصناف: أ ثم ب. و«بلا منتج» (٩٠٠) عُدّ صنفاً فأخذ الفئةَ أ وأنزلهما');
    }

    public function test_مجموعُ_الشرائح_هو_رقمُ_المبيعات_مع_التحويل(): void
    {
        $this->rate('USD', 'KWD', '0.3333', '2026-11-30');
        // ٣ × ١٫٠٠١ × ٠٫٣٣٣٣ = ١٫٠٠٠٨٩٩٩ ⇒ ١٫٠٠١، وتقريبُ كلِّ عميلٍ وحدَه ٣ × ٠٫٣٣٤ = ١٫٠٠٢
        foreach ([7, 8, 9] as $c) $this->order('2026-12-01', [[11, '1.001']], ['currency_code' => 'USD', 'partner_odoo_id' => $c]);
        $this->assertSame(SalesMetrics::compareForCompany($this->co->id, $this->q('2025-12-31', '2026-12-30'))->current, CustomerBook::forCompany($this->co->id)->segments()['total']);
    }

    public function test_تبديلُ_عملة_الأساس_لا_يقرأ_محفوظاً_بالعملة_السابقة(): void
    {
        $this->set('fin.base_currency', 'KWD');
        $usd = $this->source($this->co, 'USD', 5);   // شركةٌ من مصدرين بعملتين: العرضُ بعملة الأساس
        $this->synced($usd, '2026-12-31 20:59:59', null);
        foreach (['2026-11-30', '2026-12-29'] as $d) $this->rate('USD', 'KWD', '0.3', $d);
        $this->order('2026-12-01', [[11, '100']]);
        $this->order('2026-12-01', [[11, '100']], ['currency_code' => 'USD'], $usd);
        $this->assertSame('130.000', CustomerBook::forCompany($this->co->id)->segments()['total']);
        $this->set('fin.base_currency', 'USD');
        $s = CustomerBook::forCompany($this->co->id)->segments();
        $this->assertSame(['ok', '433.33'], [$s['state'], $s['total']], 'مفتاحُ الحفظ لا يحمل عملةَ العرض: ' . $s['reason']);
    }

    // ── الأسماء والحقول ──

    public function test_اسمُ_العميل_المحجوبُ_حقلاً_يُحجب_هنا(): void
    {
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[11, '5000']]);
        $u = $this->reader([$this->co->id], self::ALL, ['field_rules' => ['clients' => ['name' => 'hide']]]);
        $this->assertSame('hide', hub_field_mode($u, 'clients', 'name'));
        $html = (string) $this->actingAs($u)->get(route('companycustomers.index', ['company' => $this->co->id]))->assertOk()->getContent();
        $this->assertFalse(str_contains($html, 'صيدليةُ الواحة'), 'الاسمُ محجوبٌ عن الدور في وحدة العملاء وظاهرٌ في «عملاؤنا ومن نخسره»');
    }

    public function test_كميّةُ_المخزون_المحجوبةُ_حقلاً_تُحجب_هنا(): void
    {
        $this->stock(11, '271828');
        $u = $this->reader([$this->co->id], self::ALL, ['field_rules' => ['stock' => ['qty' => 'hide']]]);
        $this->assertSame('hide', hub_field_mode($u, 'stock', 'qty'));
        $r = $this->actingAs($u)->get(route('companystock.index', ['company' => $this->co->id, 'state' => 'all']));
        $this->assertFalse(str_contains((string) $r->getContent(), '271,828'), 'الكميّةُ محجوبةٌ عن الدور في وحدة المخزون وظاهرةٌ هنا');
    }
}
