<?php

namespace Tests\Feature\Commerce;

use App\Models\Setting;
use App\Support\Metrics\Commerce\AbcRanking;
use App\Support\Metrics\Commerce\CustomerBook;
use App\Support\Metrics\Commerce\ProductClasses;
use App\Support\Metrics\Commerce\RfmRules;
use App\Support\Metrics\Commerce\Subscriptions;
use App\Support\Money\Money;
use App\Support\Platform\CompanyFeatures;
use App\Support\Sources\MirrorScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Metrics\MirrorFixture;
use Tests\TestCase;

/** شرائحُ العملاء ومن توقّف منهم والأصنافُ والاشتراكات — كلُّ رقمٍ يُحسب من المرآة على الورق */
class CustomerBookTest extends TestCase
{
    use MirrorFixture;

    private const NAMES = ['fin' => ['v' => 1], 'clients' => ['v' => 1]];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 08:10', config('app.timezone')));   // آخرُ يومٍ مكتمل: ٣٠
        $this->bootMirror();
        $this->customer(7, 'صيدليةُ الواحة');
        $this->customer(8, 'عيادةُ النور');
        $this->customer(9, 'متجرُ البحر');
    }

    private function key(int $id): string
    {
        return "c:{$this->src->connection_id}:{$id}";
    }

    private function book(array $matrix = self::NAMES): CustomerBook
    {
        return CustomerBook::forReader($this->reader([$this->co->id], $matrix), $this->co->id);
    }

    public function test_كلُّ_درجةٍ_لها_شريحةٌ_واحدة_والحدودُ_كما_أُعلنت(): void
    {
        $seen = [];
        for ($r = 1; $r <= 5; $r++) for ($f = 1; $f <= 5; $f++) for ($m = 1; $m <= 5; $m++) $seen[RfmRules::match($r, $f, $m)] = true;
        $this->assertCount(count(RfmRules::SEGMENTS), $seen, 'شريحةٌ لا يبلغها أحدٌ تعريفٌ ميّت');

        $days = ['30', '60', '120', '240'];
        $this->assertSame([5, 5, 4, 3, 2, 1], array_map(fn ($d) => RfmRules::recency($d, $days), [0, 30, 31, 61, 240, 241]));
        $this->assertSame([1, 2, 2, 3, 5], array_map(fn ($n) => RfmRules::ascending($n, ['1', '2', '4', '8']), [1, 2, 2, 3, 9]));
        $cuts = ['days' => $days, 'orders' => ['1', '2', '4', '8'], 'amounts' => ['1000', '5000', '20000', '50000']];
        $this->assertSame('آخرُ أمرٍ قبل 60 يوماً فأقلّ، الأوامر أكثرُ من 4، القيمة أكثرُ من 20000 د.ك', RfmRules::condition('champions', $cuts, 'د.ك'));
        $this->assertSame('آخرُ أمرٍ قبل 61 إلى 120 يوماً، الأوامر 2 فأقلّ، القيمة 20000 د.ك فأقلّ', RfmRules::condition('attention', $cuts, 'د.ك'));
        $this->assertSame('آخرُ أمرٍ قبل 241 يوماً فأكثر، الأوامر 1 فأقلّ', RfmRules::condition('lost', $cuts, 'د.ك'));
    }

    public function test_مجموعُ_الشرائح_هو_مبيعاتُ_السنة_ولكلِّ_عميلٍ_شريحة(): void
    {
        foreach (['2026-12-20', '2026-12-01', '2026-11-01', '2026-10-01', '2026-09-01'] as $d) $this->order($d, [[1, '5000']]);
        $this->order('2026-02-01', [[1, '300']], ['partner_odoo_id' => 8]);
        $this->order('2026-12-25', [[1, '40.250']], ['partner_odoo_id' => 9]);
        $this->order('2026-12-25', [[1, '9.750']], ['partner_odoo_id' => null]);
        $this->order('2025-12-30', [[1, '999']]);                              // خارج ٣٦٥ يوماً
        $this->order('2026-12-31', [[1, '888']]);                              // يومٌ لم يكتمل
        $this->order('2026-12-10', [[1, '777']], ['state' => 'draft']);

        $s = $this->book()->segments();
        $this->assertSame(['ok', '2025-12-31', '2026-12-30', 3, '25350.000', '9.750'], [$s['state'], $s['window']['from'], $s['window']['to'], $s['customers'], $s['total'], $s['unnamed']['amount']]);
        $this->assertSame(['champions', 'lost', 'new'], array_map(fn ($id) => $s['members'][$this->key($id)]['segment'], [7, 8, 9]));
        $by = array_column($s['segments'], null, 'key');
        $this->assertSame([1, '25000.000', '98.6'], [$by['champions']['customers'], $by['champions']['amount'], $by['champions']['share']]);
        $this->assertSame($s['total'], \App\Support\Metrics\SalesMetrics::compareForCompany($this->co->id, $this->q('2025-12-31', '2026-12-30'))->current, 'رقمُ المبيعات نفسُه');
    }

    public function test_توقّف_بإيقاعه_هو_لا_بعددِ_أيّامٍ_واحد(): void
    {
        // كلَّ عشرة أيّام ثم صمتٌ ٦٠ يوماً: توقّف
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[1, '100']]);
        // كلَّ تسعين يوماً وصمتُه ٦٠: على إيقاعه
        foreach (['2026-02-04', '2026-05-05', '2026-08-03', '2026-11-01'] as $d) $this->order($d, [[1, '900']], ['partner_odoo_id' => 8]);
        // ثلاثُ زياراتٍ: لا إيقاعَ يُحكم به
        foreach (['2026-01-01', '2026-01-05', '2026-01-09'] as $d) $this->order($d, [[1, '50']], ['partner_odoo_id' => 9]);
        // موسميّ: دفعتان بينهما ٣٠٠ يوم، وصمتُه أقصرُ من انقطاعه السابق
        foreach (['2025-08-01', '2025-08-05', '2025-08-09', '2026-06-05', '2026-06-09'] as $d) $this->order($d, [[1, '10']], ['partner_odoo_id' => 10]);

        $l = $this->book()->lapsed();
        $this->assertSame([3, 1], [$l['regular'], $l['irregular']]);
        $this->assertSame([$this->key(7)], array_keys($l['rows']));
        $r = $l['rows'][$this->key(7)];
        $this->assertSame([4, '2026-11-01', 59, '10', 10, '5.9', '400.000'], [$r['visits'], $r['last'], $r['silent'], $r['every'], $r['longest'], $r['missed'], $r['amount']]);

        $this->order('2026-12-29', [[1, '1']], ['partner_odoo_id' => 7]);
        $this->assertSame([], $this->book()->lapsed()['rows'], 'عاد فاشترى');
    }

    public function test_المجهولُ_يبقى_مجهولاً(): void
    {
        $this->order('2026-12-01', [[1, '10']], ['currency_code' => 'USD']);
        $s = $this->book()->segments();
        $this->assertSame(['missing_exchange_rate', null, []], [$s['state'], $s['total'], $s['segments']]);
        $this->rate('USD', 'KWD', '0.3', '2026-11-25');
        $this->assertSame('3.000', $this->book()->segments()['total']);

        \Illuminate\Support\Facades\DB::table('odoo_sync_cursors')->update(['first_completed_at' => null]);
        $this->assertSame('never_synced', $this->book()->segments()['state']);
        $this->assertSame('never_synced', $this->book()->lapsed()['state']);
    }

    public function test_استيرادٌ_متوقّفٌ_يقيس_حتى_آخر_يومه(): void
    {
        foreach (['2026-10-02', '2026-10-12', '2026-10-22', '2026-11-01'] as $d) $this->order($d, [[1, '100']]);
        $this->synced($this->src, '2026-11-10 20:59:59');
        $b = $this->book();
        $this->assertSame([[], false, '2026-11-10'], [$b->lapsed()['rows'], $b->coverage->isWhole(), $b->coverage->asOf], 'صمتُ الاستيراد ليس صمتَ العميل');
    }

    public function test_العزل_شركةٌ_أخرى_ودورٌ_بلا_الوحدة_وحسابان_وقدرةٌ_مطفأة(): void
    {
        $other = $this->company('شركة باء');
        $s2 = $this->source($other, 'KWD');
        $this->synced($s2);
        $this->order('2026-12-01', [[1, '100']]);
        $this->order('2026-12-01', [[1, '7']], [], $s2);
        $u = $this->reader([$other->id], self::NAMES);
        $this->assertSame('no_source', CustomerBook::forReader($u, $this->co->id)->segments()['state']);
        $mine = CustomerBook::forReader($u, $other->id)->segments();
        $this->assertSame(['7.000', ["c:{$s2->connection_id}:7"]], [$mine['total'], array_keys($mine['members'])]);
        $this->assertSame('not_permitted', $this->book(['clients' => ['v' => 1]])->segments()['state']);
        $this->assertSame([$this->key(7) => 'عميل'], $this->book(['fin' => ['v' => 1]])->labels([$this->key(7)]));
        $this->assertSame([$this->key(7) => 'صيدليةُ الواحة'], $this->book()->labels([$this->key(7)]));

        CompanyFeatures::set($this->owner, MirrorScope::FEATURE, $this->co->id, false, 'إيقاف');
        $this->assertSame('no_source', $this->book()->segments()['state']);
        $this->assertSame('no_source', Subscriptions::forReader($this->reader([$this->co->id], self::NAMES), $this->co->id)->summary()['state']);
    }

    // ── ABC ──

    public function test_الأصنافُ_بحصّتها_التراكميّة_والمجموعُ_كاملٌ(): void
    {
        $m = fn (string $v) => Money::of($v, 'KWD');
        $r = AbcRanking::of(['a' => $m('70'), 'b' => $m('20'), 'c' => $m('6'), 'd' => $m('4'), 'e' => $m('0'), 'f' => $m('-5')], 'KWD', [80, 15]);
        $this->assertSame(['a' => 'A', 'b' => 'A', 'c' => 'B', 'd' => 'C', 'e' => '-', 'f' => '-'], array_map(fn ($e) => $e['class'], $r->entries));
        $this->assertSame([2, '90.000', '90.0'], array_values($r->classes['A']));
        $this->assertSame([2, '-5.000', null], array_values($r->classes['-']));

        $this->order('2026-12-01', [[1, '80'], [2, '20']]);
        $a = ProductClasses::forReader($this->reader([$this->co->id]), $this->co->id);
        $this->assertSame([[1, '80.000', '80.0'], [1, '20.000', '20.0']], [array_values($a['classes']['A']), array_values($a['classes']['B'])]);
        $this->assertSame('not_permitted', ProductClasses::forReader($this->reader([$this->co->id], ['stock' => ['v' => 1]]), $this->co->id)['state']);
    }

    public function test_حدودٌ_مكتوبةٌ_خطأً_تعود_إلى_الافتراض(): void
    {
        foreach (['commerce.rfm_days' => '90,30,10', 'commerce.abc_a' => '500'] as $k => $v) Setting::updateOrCreate(['key' => $k], ['value' => $v]);
        Cache::forget('settings:all');
        $this->assertSame(['30', '60', '120', '240'], \App\Support\Metrics\Commerce\CommerceSettings::rfm()['days']);
        $this->assertSame([99, 1], \App\Support\Metrics\Commerce\CommerceSettings::abc());
    }

    // ── الاشتراكات ──

    public function test_اشتراكاتُ_أودو_شهرياً_وحركتُها(): void
    {
        $sub = fn () => Subscriptions::forReader($this->reader([$this->co->id], self::NAMES), $this->co->id);
        $this->assertSame('none', $sub()->summary()['state']);
        $this->assertStringContainsString('لا تعلن', $sub()->summary()['reason']);
        $this->order('2026-12-02', [[1, '5']], ['is_subscription' => false]);
        $this->assertSame('لا اشتراكاتَ في أودو لهذه الشركة', $sub()->summary()['reason']);

        $this->subscription('100', ['starts_day' => '2026-02-01', 'ends_day' => '2027-01-20', 'next_invoice_day' => '2027-01-01']);
        $this->subscription('20.500', ['starts_day' => '2026-12-05', 'next_invoice_day' => '2026-12-05']);
        $this->subscription(null, ['starts_day' => '2026-03-01']);
        $this->subscription('70', ['subscription_state' => '4_paused', 'starts_day' => '2026-03-01']);
        $this->subscription('30', ['subscription_state' => '6_churn', 'starts_day' => '2026-03-01', 'ends_day' => '2026-12-10']);
        $this->subscription('30', ['subscription_state' => '6_churn', 'starts_day' => '2026-03-01']);
        $this->subscription('55', ['subscription_state' => '1_draft', 'state' => 'draft', 'starts_day' => '2026-12-20']);
        $s = $sub()->summary();
        $this->assertSame(['اشتراكات أودو شهرياً', '120.500', 1, 1], [$s['name'], $s['monthly'], $s['unpriced'], $s['closed_undated']]);
        $this->assertSame(['active' => 3, 'renewing' => 1, 'overdue' => 1, 'started' => 1, 'ended' => 1, 'paused' => 1], $s['counts']);
        foreach ($s['counts'] as $k => $n) $this->assertSame($n, $sub()->page($k)->total(), $k);
        $this->assertSame('صيدليةُ الواحة', $sub()->page('renewing')->items()[0]['customer']);
        $blind = Subscriptions::forReader($this->reader([$this->co->id]), $this->co->id)->page('renewing')->items()[0];
        $this->assertNull($blind['customer']);
    }
}
