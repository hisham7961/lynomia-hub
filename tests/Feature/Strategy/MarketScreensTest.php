<?php

namespace Tests\Feature\Strategy;

use App\Models\Competitor;
use App\Models\Strategy\CompetitorItem;
use App\Models\Strategy\CompetitorPrice;
use Tests\TestCase;

/** من أوّل شاشةٍ إلى آخرها بما يضغطه الناس: صنفٌ وسعرٌ وربطٌ ومقارنةٌ وسحب */
class MarketScreensTest extends TestCase
{
    use MarketFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootMarket();
    }

    private function send(array $in)
    {
        return $this->actingAs($this->rep)->post(route('market.act'), $in);
    }

    public function test_الطريقُ_كاملاً(): void
    {
        $this->rival->update(['price_from' => '30', 'price_to' => '90', 'currency' => 'د.ك', 'billing' => 'شهري', 'pricing' => 'ثلاث باقات']);
        $page = route('market.rival', $this->rival->id);
        $this->actingAs($this->rep)->get(route('market.index'))->assertOk()->assertSee('متاجر الخليج')->assertSee('لا سعرَ يُقارن اليوم')->assertSee('لا صنفَ مسجلاً له')->assertSee('من 30 إلى 90');
        $this->get($page)->assertOk()->assertSee('ابدأ بأول صنفٍ له')->assertSee('في سجله بلا تاريخ')->assertSee('ثلاث باقات');

        // صنفٌ بسعرٍ أول، بأرقامٍ عربية وفاصلةٍ عشرية عربية
        $this->send(['do' => 'add', 'company' => $this->co->id, 'rival' => $this->rival->id, 'name' => 'باقة النمو', 'period' => 'month', 'amount' => '٤٥٫٥', 'currency' => 'KWD', 'seen_on' => '2026-07-02', 'price_url' => 'https://rival.example.test/plans'])->assertSessionHasNoErrors()->assertRedirect();
        $i = CompetitorItem::sole();
        $this->assertSame(['45.500', 'KWD', '2026-07-02', $this->rep->id], [CompetitorPrice::sole()->amount, CompetitorPrice::sole()->currency, CompetitorPrice::sole()->seen_on->toDateString(), CompetitorPrice::sole()->seen_by]);
        $html = (string) $this->get($page)->assertOk()->assertSee('لم يُربط بما نبيعه')->assertSee('باقة المتاجر (خدمة)')->getContent();
        $this->assertSame(1, preg_match('/name="seen" value="([0-9a-f]{40})"/', $html, $m));
        $this->send(['do' => 'link', 'item' => $i->id, 'ours' => 'services:' . $this->service->id, 'seen' => $m[1], 'link_note' => 'كلاهما للمتاجر الصغيرة'])->assertSessionHasNoErrors();
        $this->get($page)->assertSee('أرخص منا بـ9٪')->assertSee('كلاهما للمتاجر الصغيرة')->assertSee('لم يُذكر إن كان سعرُهم شاملاً الضريبة');
        $this->get(route('market.index'))->assertOk()->assertSeeInOrder(['السعرُ المقارَن اليوم أرخصُ من سعرنا.', 'باقة المتاجر', 'باقة النمو', 'رآه', '2026-07-02', 'أرخص منا بـ9٪', 'المنافسون']);
        $this->send(['do' => 'unlink', 'item' => $i->id])->assertSessionHasNoErrors();
        $this->get($page)->assertSee('لم يُربط بما نبيعه');
        $this->send(['do' => 'state', 'item' => $i->id, 'state' => 'dropped'])->assertSessionHasNoErrors();
        $this->get($page)->assertDontSee('باقة النمو');
        $this->send(['do' => 'state', 'item' => $i->id, 'state' => 'shown'])->assertNotFound();
        $this->assertSame(1, CompetitorPrice::count(), 'ما أوقفنا متابعتَه يبقى تاريخُه');
    }

    public function test_الوسيطُ_يظهر_بثلاثة(): void
    {
        foreach (['40', '45', '60'] as $k => $a) $this->link($this->item(['name' => 'باقة ' . $k, 'amount' => $a]));
        $this->actingAs($this->rep)->get(route('market.index'))->assertOk()->assertSee('2 من 3 أرخصُ من سعرنا.')->assertSee('الوسيط من 3 أسعار')->assertSeeInOrder(['45.000', 'أدناها', '40.000', 'أعلاها', '60.000']);
    }

    public function test_مدخلٌ_معطوب_يقول_ما_يُصلحه(): void
    {
        $i = $this->item();
        $ok = ['do' => 'price', 'item' => $i->id, 'amount' => '5', 'currency' => 'KWD', 'seen_on' => '2026-07-01', 'price_url' => 'https://rival.example.test/plans'];
        foreach ([['amount' => '-5'], ['amount' => 'خمسة'], ['amount' => '1e3'], ['currency' => 'ريال'], ['seen_on' => '2026-07-03'], ['seen_on' => ''], ['price_url' => 'javascript:alert(1)'], ['price_url' => ''], ['kind' => 'أي'], ['tax' => 'x'], ['starts_on' => '2026-07-05', 'ends_on' => '2026-07-01']] as $bad) {
            $this->send($bad + $ok)->assertSessionHasErrors(array_key_last($bad));
        }
        $this->assertSame('اختر لـ«اليوم الذي رأيته فيه» اليومَ أو يوماً قبله.', $this->send(['seen_on' => '2026-07-09'] + $ok)->getSession()->get('errors')->first());
        $this->assertSame(1, CompetitorPrice::count());
        // صنفٌ بسعرٍ بلا يومه أو رابطه لا يُحفظ نصفَ حفظ
        $this->send(['do' => 'add', 'rival' => $this->rival->id, 'name' => 'آخر', 'period' => 'once', 'amount' => '5', 'currency' => 'KWD'])->assertSessionHasErrors(['seen_on', 'price_url']);
        foreach ([['do' => 'nothing', 'item' => $i->id], ['do' => 'price'], ['do' => 'price', 'item' => 'x']] as $bad) $this->assertContains($this->send($bad)->getStatusCode(), [302, 422]);
        $this->assertSame(1, CompetitorItem::count());
        $this->send(['do' => ['x'], 'item' => $i->id])->assertStatus(422);
        $this->get(route('market.index', ['company' => ['x']]))->assertOk();
    }

    public function test_حالاتٌ_فارغة_صادقة(): void
    {
        $this->rival->delete();
        $this->actingAs($this->rep)->get(route('market.index'))->assertOk()->assertSee('لا منافسَ مسجلاً لهذه الشركة')->assertSee('أضف منافساً');
        $this->get(route('market.rival', $this->rival->id))->assertNotFound();
        Competitor::create(['name' => 'جديد']);
        $eyes = $this->reader([$this->co->id], ['competitors' => ['v' => 1]]);
        $this->actingAs($eyes)->get(route('market.index'))->assertOk()->assertSee('جديد')->assertDontSee('أضف منافساً');
    }
}
