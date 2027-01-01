<?php

namespace Tests\Feature\Review39;

use App\Models\Strategy\CompetitorPrice;
use App\Models\Strategy\WatchedPage;
use App\Models\User;
use App\Support\Insights\Strategy\Market\PageFinds;
use App\Support\Insights\Strategy\SectionAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** القاعدةُ الجديدة: يُعرض ما تقوله الصفحةُ حرفاً، ويكتب الإنسانُ السعر */
class FourthLookTest extends TestCase
{
    use PageFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootPages();
        $this->travelTo('2027-03-01 10:00:00');
    }

    private function page(string $body, ?array $offer = null, array $more = []): WatchedPage
    {
        $pad = '<p>يصلك خلال يومين إلى باب البيت في كل مناطق الكويت</p>';
        $this->web[self::PAGE] = '<html><head><title>متجر</title></head><body>' . $body . $pad . ($offer === null ? '' : '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'كرسي', 'offers' => $offer + ['@type' => 'Offer', 'price' => '30', 'priceCurrency' => 'KWD']] + $more, JSON_UNESCAPED_UNICODE) . '</script>') . '</body></html>';

        return $this->watch(['facts' => '1']);
    }

    private function seen(WatchedPage $p): array
    {
        return PageFinds::of($this->rep, [$p->id])[$p->id]['versions'][0];
    }

    private function write(WatchedPage $p, array $x, ?User $u = null)
    {
        $v = $this->seen($p);

        return $this->actingAs($u ?? $this->rep)->post(route('market.pages.act'), $x + ['do' => 'write', 'page' => $p->id, 'version' => $v['id'], 'seen' => $v['seen'], 'line' => array_key_first($v['lines']), 'name' => 'كرسي', 'amount' => '30', 'currency' => 'KWD', 'for' => 'once']);
    }

    /** ما كان يُعرض خطأً: سطرُه الآن كما هو، وما حوله معه */
    #[DataProvider('words')]
    public function test_the_words_are_shown_as_they_are(string $body, array $see): void
    {
        $v = $this->seen($this->page('<h3>كرسي</h3>' . $body));
        $all = [];
        foreach ($v['lines'] as $l) $all = [...$all, ...$l['before'], $l['line'], ...$l['after']];
        foreach ($see as $s) $this->assertContains($s, $all);
        $this->assertSame([], CompetitorPrice::all()->all());
    }

    public static function words(): array
    {
        return [
            'icon currency' => ['<div>120 ر.س</div><div>99 <i class="sar-icon"></i></div>', ['120 ر.س', '99']],
            'saving' => ['<div>99</div><div>Savings 3 KD</div>', ['99', 'Savings 3 KD']],
            'instalment' => ['<div>أو 4 مرات بدون فوائد 10 د.ك</div>', ['أو 4 مرات بدون فوائد 10 د.ك']],
            'from' => ['<div>Prices start at 30 KD</div>', ['Prices start at 30 KD']],
            'monthly' => ['<div>10 د.ك</div><div>شهرياً</div>', ['10 د.ك', 'شهرياً']],
            'range' => ['<p>باقة 10 - 20 د.ك</p>', ['باقة 10 - 20 د.ك']],
            'space thousands' => ['<p>باقة 1 200 د.ك</p>', ['باقة 1 200 د.ك']],
            'canadian' => ['<p>باقة 45 دولار كندي</p>', ['باقة 45 دولار كندي']],
        ];
    }

    #[DataProvider('differ')]
    public function test_data_and_words_that_differ_are_said_to(string $body): void
    {
        $p = $this->page('<h1>كرسي</h1>' . $body, []);
        $this->assertGreaterThan(0, $this->seen($p)['apart']);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee('الصفحة تقول');
    }

    public static function differ(): array
    {
        return [
            'stale, shipping line' => ['<div>20 د.ك</div><p>أضف إلى السلة</p><p>وصف</p><p>توصيل مجاني فوق 30 د.ك</p>'],
            'stale, neighbour' => ['<div>20 د.ك</div><p>وصف</p><p>قد يعجبك</p><h3>طاولة</h3><div>30 د.ك</div>'],
            'same number in dollars' => ['<div>US$30</div>'],
            'same number in Saudi riyals' => ['<div>30 ر.س</div>'],
        ];
    }

    public function test_a_subscription_in_the_data_is_in_sight(): void
    {
        $v = $this->seen($this->page('<h1>كرسي</h1><div>30 د.ك</div>', ['category' => 'Subscription'], ['description' => 'اشتراك شهري يُجدَّد']));
        $this->assertStringContainsString('category: Subscription', $v['stated'][0]);
        $this->assertStringContainsString('اشتراك شهري يُجدَّد', $v['stated'][0]);
    }

    public function test_odd_amounts_are_refused_not_an_error(): void
    {
        $p = $this->page('<h1>كرسي</h1><div>30 د.ك</div>', []);
        foreach (['1.1234567', '30.0000001', '1e3', '-3', '0', '99999999999999999999', ['a'], '٣٠،٥'] as $bad) $this->assertLessThan(500, $this->write($p, ['amount' => $bad])->getStatusCode(), json_encode($bad));
        foreach (['1.1234567', '1e3', ['x']] as $bad) $this->assertLessThan(500, $this->write($p, ['amount' => '25', 'confirm' => $bad])->getStatusCode(), 'confirm ' . json_encode($bad));
        $this->assertSame(0, CompetitorPrice::query()->where('amount', '<=', 0)->count());
        foreach (['currency', 'for', 'line'] as $k) $this->write($p, [$k => ''])->assertSessionHasErrors($k);
    }

    /** السعرُ المكتوبُ وسطرُه لا يصلان شركةً أخرى ولا من حُجب عنه */
    public function test_the_saved_price_and_its_words_stay_where_they_may_be_read(): void
    {
        $p = $this->page('<h1>كرسي</h1><div>ثمنه 73.250 د.ك</div>');
        $this->write($p, ['amount' => '73.25'])->assertSessionHasNoErrors();
        $price = CompetitorPrice::sole();
        $this->assertSame((string) $this->co->id, (string) $price->company_id);
        $other = $this->company('شركة باء');
        $this->feature(SectionAccess::MARKET, $other);
        $masked = $this->reader([$this->co->id], self::marketMatrix(), ['field_rules' => ['competitors' => ['priceFrom' => 'hide']]]);
        $far = $this->reader([$other->id], self::marketMatrix());
        $at = route('market.rival', $this->rival->id);
        $this->assertStringContainsString('73.25', (string) $this->actingAs($this->rep)->get($at)->assertOk()->getContent());
        foreach ([$at, route('market.pages'), route('market.index')] as $url) foreach ([$masked, $far] as $u) {
            $this->assertStringNotContainsString('73.25', (string) $this->actingAs(User::find($u->id))->get($url)->getContent(), $url);
        }
        $this->actingAs(User::find($masked->id))->get($at)->assertOk();
    }
}
