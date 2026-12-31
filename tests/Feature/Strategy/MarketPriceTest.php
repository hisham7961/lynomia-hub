<?php

namespace Tests\Feature\Strategy;

use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use App\Models\StockItem;
use App\Support\Insights\Strategy\Market\OurOffer;
use App\Support\Insights\Strategy\Market\PriceBeside;
use App\Support\Insights\Strategy\Market\RivalBook;
use App\Support\Insights\Strategy\Market\RivalDesk;
use App\Support\Money\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** قواعدُ السعر: متى يُقارن، ومتى لا، ولماذا. كلُّ رقمٍ هنا محسوبٌ على الورق */
class MarketPriceTest extends TestCase
{
    use MarketFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMarket();
    }

    public function test_المقارنةُ_على_أساسٍ_واحد(): void
    {
        $i = $this->item();
        $this->assertSame([], $this->beside($i), 'لا مقارنةَ قبل أن يربطه إنسان');
        $this->link($i);
        $b = $this->beside($i);
        $this->assertTrue($b['ok']);
        $this->assertSame(['-10', '45.000'], [$b['percent'], (string) $b['theirs']->amount->toScale(3)]);

        // اشتراكٌ سنويّ: 480 في السنة هي 40 في الشهر، أقلُّ بعشرين بالمئة
        $year = $this->link($this->item(['name' => 'باقة السنة', 'period' => 'year', 'amount' => '480']));
        $b = $this->beside($year);
        $this->assertSame(['-20', '40.000'], [$b['percent'], (string) $b['theirs']->amount->toScale(3)]);
        $this->assertStringContainsString('حُسب شهرياً', implode(' ', $b['notes']));

        // الدفعُ مرةً لا يُقارن باشتراك
        $once = $this->link($this->item(['name' => 'رخصة دائمة', 'period' => 'once', 'amount' => '300']));
        $this->assertSame([false, ['سعرُنا اشتراكٌ وسعرُهم يُدفع مرة']], [$this->beside($once)['ok'], $this->beside($once)['why']]);
    }

    public function test_الكميةُ_ما_قاله_من_ربط(): void
    {
        $this->service->update(['cycle' => 'مرة واحدة', 'price' => '10']);
        $i = $this->link($this->item(['name' => 'عطر', 'size' => '100 مل', 'period' => 'once', 'amount' => '30']), ['our_qty' => '50', 'their_qty' => '100', 'unit' => 'مل']);
        $b = $this->beside($i);
        // عبوتُهم مئةٌ بثلاثين، فمثلُ خمسينَ خمسةَ عشر
        $this->assertSame(['50', '15.000'], [$b['percent'], (string) $b['theirs']->amount->toScale(3)]);
        foreach ([['our_qty' => '50'], ['our_qty' => '50', 'their_qty' => '100']] as $bad) {
            try {
                $this->link($i, $bad);
                $this->fail('كميةٌ ناقصة قُبلت');
            } catch (ValidationException) {
                $this->assertSame('50.000', $i->refresh()->our_qty);
            }
        }
    }

    public function test_عملتان_بلا_سعر_صرف_لا_تُقارنان(): void
    {
        $i = $this->link($this->item(['amount' => '150', 'currency' => 'USD']));
        $this->assertSame([false, ['لا سعرَ صرفٍ مسجلاً بين USD وKWD ليوم 2026-07-01']], [$this->beside($i)['ok'], $this->beside($i)['why']]);

        // سعرٌ مسجلٌ قبل أكثر من شهرٍ لا يحكم ذلك اليوم، وسعرُ ما بعده كذلك
        $this->rate('USD', 'د.ك', '0.3', '2026-05-01');
        $this->rate('USD', 'د.ك', '0.4', '2026-07-02');
        $this->assertFalse($this->beside($i)['ok']);
        $this->rate('USD', 'د.ك', '0.31', '2026-06-29');
        $b = $this->beside($i);
        $this->assertSame([true, '46.500', '-7'], [$b['ok'], (string) $b['theirs']->amount->toScale(3), $b['percent']]);
        $this->assertStringContainsString('سُجّل قبله بـيومين', $b['notes'][0]);
    }

    public function test_السعرُ_القديم_والعرضُ_المنتهي_خارجَ_المقارنة(): void
    {
        $i = $this->link($this->item(['seen_on' => '2026-05-18']));
        $this->assertTrue($this->beside($i)['ok'], 'رُئي قبل 45 يوماً، وهو آخرُ عمره');
        $this->travelTo('2026-07-03 09:00');
        $this->assertStringStartsWith('سعرٌ قديم، رُئي قبل 46', $this->beside($i)['why'][0]);
        $this->policy('strategy.price_days', '60');
        $this->assertTrue($this->beside($i)['ok'], 'العمرُ المعلنُ من الإعدادات');

        RivalDesk::price($this->rep, $i, ['amount' => '40', 'currency' => 'KWD', 'kind' => 'offer', 'seen_on' => '2026-07-02', 'ends_on' => '2026-07-03', 'price_url' => 'https://rival.example.test/offer']);
        $this->assertSame('-20', $this->beside($i)['percent']);
        $this->travelTo('2026-07-04 09:00');
        $this->assertSame(['انتهى العرضُ في 2026-07-03'], $this->beside($i)['why']);
        // ومن رأى في اليوم نفسِه السعرَ المعلنَ والعرضَ: ينتهي العرضُ فيقوم المعلن
        RivalDesk::price($this->rep, $i, ['amount' => '46', 'currency' => 'KWD', 'kind' => 'list', 'seen_on' => '2026-07-02', 'price_url' => 'https://rival.example.test/plans']);
        $this->assertSame('-8', $this->beside($i)['percent']);
    }

    public function test_ما_لا_سعرَ_له_يقول_لماذا(): void
    {
        $i = $this->link($this->item());
        foreach ([[['price' => null], 'لم يُكتب سعرُها في سجل الخدمات'], [['price' => '0'], 'سعرُنا المسجل صفر'], [['price' => '50', 'currency' => 'ريال'], 'عملةُ سعرنا «ريال» لا تقول أيَّ عملةٍ هي'], [['currency' => 'د.ك', 'cycle' => null], 'لم تُكتب دورةُ سعرنا في سجله']] as [$x, $why]) {
            $this->service->update($x);
            $b = $this->beside($i);
            $this->assertFalse($b['ok']);
            $this->assertContains($why, $b['why']);
            $this->assertNull($b['percent']);
        }
        RivalDesk::price($this->rep, $i, ['amount' => '20', 'currency' => 'KWD', 'kind' => 'from', 'seen_on' => '2026-07-02', 'price_url' => 'https://rival.example.test/plans']);
        $this->service->update(['cycle' => 'شهري']);
        $this->assertSame(['تغيّر أحدُ الصنفين بعد ربطهما. أكّد الربطَ من جديد', 'سعرُهم «يبدأ من»، وليس سعرَ صنفٍ بعينه'], $this->beside($this->relinkedElsewhere($i))['why']);
    }

    /** صنفٌ تغيّر اسمُ خدمتنا بعد ربطه */
    private function relinkedElsewhere(CompetitorItem $i): CompetitorItem
    {
        $this->service->update(['name' => 'باقة المتاجر الكبيرة']);

        return $i;
    }

    public function test_ما_تغيّر_بعد_الربط_يُؤكَّد_من_جديد(): void
    {
        $i = $this->link($this->item());
        RivalDesk::edit($this->rep, $i, ['name' => 'باقة النمو', 'size' => 'خمسة مستخدمين', 'period' => 'month']);
        $this->assertSame(['تغيّر أحدُ الصنفين بعد ربطهما. أكّد الربطَ من جديد'], $this->beside($i)['why']);
        // من فتح الصفحةَ قبل التغيير لا يؤكّد ما لم يره
        $old = sha1('ما رآه');
        try {
            RivalDesk::link($this->rep, $i, 'services:' . $this->service->id, [], $old);
            $this->fail('رُبط ما لم يُقرأ');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('ours', $e->errors());
        }
        $this->link($i);
        $this->assertTrue($this->beside($i)['ok']);
    }

    public function test_سعرُ_المنتج_من_المخزون_بالباركود_نفسه(): void
    {
        $p = \App\Models\Product::create(['name' => 'شامبو', 'barcode' => '6281000000017', 'company_id' => $this->co->id, 'status' => 'نشط']);
        $key = 'products:' . $p->id;
        $at = fn () => OurOffer::of((string) $this->co->id, [$key])[$key];
        $this->assertSame([null, 'لا سعرَ بيعٍ له في المخزون بالباركود نفسه'], [$at()->price, $at()->why]);
        StockItem::create(['name' => 'شامبو', 'barcode' => '6281000000017', 'company_id' => $this->company('شركة باء')->id, 'price' => '9', 'qty' => 1]);
        $this->assertNull($at()->price, 'مخزونُ شركةٍ أخرى');
        StockItem::create(['name' => 'شامبو', 'barcode' => '6281000000017', 'company_id' => $this->co->id, 'price' => '4.5', 'qty' => 1]);
        $this->assertSame('4.500', (string) $at()->price?->amount->toScale(3));
        StockItem::create(['name' => 'شامبو، مستودع ثانٍ', 'barcode' => '6281000000017', 'company_id' => $this->co->id, 'price' => '5', 'qty' => 1]);
        $this->assertSame([null, 'له في المخزون أكثرُ من سعر بيعٍ بالباركود نفسه'], [$at()->price, $at()->why]);
    }

    public function test_الوسيطُ_لثلاثةٍ_فأكثر(): void
    {
        $of = fn (string ...$n) => array_map(fn ($v) => Money::of($v, 'KWD'), $n);
        $this->assertNull(PriceBeside::among($of('10', '20')));
        $a = PriceBeside::among($of('30', '10', '20'));
        $this->assertSame(['20.000', '10.000', '30.000', 3], [(string) $a['middle']->amount->toScale(3), (string) $a['low']->amount->toScale(3), (string) $a['high']->amount->toScale(3), $a['count']]);
        $this->assertSame('25.000', (string) PriceBeside::among($of('40', '10', '20', '30'))['middle']->amount->toScale(3));
    }

    public function test_السعرُ_لا_يُعدَّل_ولا_يُحذف(): void
    {
        $i = $this->link($this->item());
        $p = CompetitorPrice::sole();
        foreach ([fn () => $p->update(['amount' => '1']), fn () => $p->delete()] as $bad) {
            try {
                $bad();
                $this->fail('عُدّل سعرٌ مسجل');
            } catch (\LogicException) {
                $this->assertSame('45.000', CompetitorPrice::sole()->amount);
            }
        }
        // ضغطتان على «احفظ» سعرٌ واحد
        $same = ['amount' => '٤٥', 'currency' => 'KWD', 'seen_on' => '2026-07-01', 'price_url' => 'https://rival.example.test/plans'];
        $this->actingAs($this->rep)->post(route('market.act'), $same + ['do' => 'price', 'item' => $i->id])->assertSessionHasNoErrors();
        $this->assertSame(1, CompetitorPrice::count());

        RivalDesk::price($this->rep, $i, ['amount' => '4.5', 'currency' => 'KWD', 'seen_on' => '2026-07-02', 'price_url' => 'https://rival.example.test/plans']);
        $wrong = CompetitorPrice::query()->orderByDesc('id')->first();
        RivalDesk::withdraw($this->rep, $i, $wrong->id, 'نقطةٌ في غير مكانها');
        $this->assertSame(['-10', 2], [$this->beside($i)['percent'], CompetitorPrice::count()]);
        $row = RivalBook::items($this->rep, (string) $this->co->id)['rows'][0];
        $this->assertSame('نقطةٌ في غير مكانها', $row['history'][0]['withdrawn']);
        try {
            RivalDesk::withdraw($this->rep, $i, $wrong->id, 'ثانيةً');
            $this->fail('سُحب مرتين');
        } catch (ValidationException) {
            $this->assertSame('نقطةٌ في غير مكانها', $wrong->refresh()->withdrawn_why);
        }
    }

    public function test_لا_صنفَ_مرتين_وما_اختفى_يعود_بسعره(): void
    {
        $i = $this->link($this->item());
        try {
            $this->item(['name' => '  باقة   النمو ']);
            $this->fail('صنفٌ مكرر');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }
        $this->assertSame([1, 1], [CompetitorItem::count(), CompetitorPrice::count()]);
        $this->item(['country' => 'قطر']);
        RivalDesk::state($this->rep, $i, 'gone');
        $this->assertSame(['لم يعد معروضاً عندهم منذ 2026-07-02'], $this->beside($i)['why']);
        RivalDesk::price($this->rep, $i, ['amount' => '44', 'currency' => 'KWD', 'seen_on' => '2026-07-02', 'price_url' => 'https://rival.example.test/plans']);
        $this->assertSame(['shown', '-12'], [$i->refresh()->state, $this->beside($i)['percent']]);
        $this->assertSame('45.000', (string) RivalBook::items($this->rep, (string) $this->co->id, (string) $this->rival->id)['rows'][0]['moved']['was']->amount->toScale(3));
    }

    public function test_استعلاماتٌ_ثابتة_مهما_كثرت_الأصناف(): void
    {
        $many = function (int $n) {
            foreach (range(1, $n) as $k) $this->link($this->item(['name' => 'صنف ' . $n . '-' . $k]));
        };
        $count = function () {
            DB::flushQueryLog();
            DB::enableQueryLog();
            RivalBook::items($this->rep, (string) $this->co->id);

            return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
        };
        $many(2);
        $count();
        $two = $count();
        $many(8);
        $this->assertSame($two, $count());
    }
}
