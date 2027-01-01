<?php

namespace Tests\Feature\Review39;

use App\Models\Strategy\PageVersion;
use App\Support\Research\Extraction\PriceLines;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** المراجعةُ الثالثة: ما أعلنته الصفحةُ بياناً ويخالفه ما تقوله لزائرها */
class ThirdLookTest extends TestCase
{
    use PageFixture;

    /** @param array<string, mixed> $offer @param array<string, mixed> $more */
    private static function stated(string $body, array $offer = [], array $more = []): array
    {
        $h = '<html><body>' . $body . '<script type="application/ld+json">' . json_encode(['@context' => 'https://schema.org', '@type' => 'Product', 'name' => 'كرسي', 'offers' => $offer + ['@type' => 'Offer', 'price' => '30', 'priceCurrency' => 'KWD']] + $more, JSON_UNESCAPED_UNICODE) . '</script></body></html>';

        return array_map(fn ($p) => "{$p['amount']} {$p['currency']}", PriceLines::in($h, PriceLines::text($h))['prices']);
    }

    /** @return array<string, array{0: string}> */
    public static function against(): array
    {
        $now = '<h1>كرسي</h1><div>20 د.ك</div><p>أضف إلى السلة</p><p>وصف</p>';

        return [
            'stale data, and the old number only in the free-shipping line' => [$now . '<p>توصيل مجاني فوق 30 د.ك</p>'],
            'stale data, and the old number only on a recommended product' => [$now . '<p>قد يعجبك</p><h3>طاولة</h3><div>30 د.ك</div>'],
            'visible in dollars' => ['<h1>كرسي</h1><div>$30</div>'],
            'visible in riyals' => ['<h1>كرسي</h1><div>30 ريال</div>'],
            'another currency on the line below' => ['<h1>كرسي</h1><div>30</div><div>ر.س</div>'],
        ];
    }

    #[DataProvider('against')]
    public function test_data_that_the_page_contradicts_is_not_offered(string $body): void
    {
        $this->assertSame([], self::stated($body));
    }

    public function test_a_subscription_named_in_the_data_is_not_a_one_time_price(): void
    {
        $v = '<h1>كرسي</h1><div>30 د.ك</div>';
        $this->assertSame([[], []], [self::stated($v, ['category' => 'Subscription']), self::stated($v, [], ['description' => 'اشتراك شهري يُجدَّد'])]);
    }

    public function test_page_words_are_escaped_and_bounded(): void
    {
        $this->bootPages();
        $this->web[self::PAGE] = self::html(['&lt;script&gt;alert(7)&lt;/script&gt; 30 د.ك', str_repeat('طويل ', 2000) . '40 د.ك', ...array_map(fn ($i) => "صنف {$i} بسعر {$i} د.ك", range(1, 200))]);
        $this->watch(['facts' => '1']);
        $html = (string) $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->getContent();
        $this->assertStringNotContainsString('<script>alert(7)', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(7)', $html);
        $this->assertSame(30, substr_count($html, 'name="line"'));
        foreach (PriceLines::lines(PageVersion::sole()->text) as $l) $this->assertLessThanOrEqual(301, mb_strlen($l['line']));
    }
}
