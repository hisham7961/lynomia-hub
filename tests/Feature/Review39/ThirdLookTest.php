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

    /** @return array<string, array{0: string, 1: string}> */
    public static function against(): array
    {
        $vague = 'نصُّ الصفحة لا يسمّي عملتَه بوضوح';

        return [
            'visible in dollars' => ['<div>$30</div>', $vague],
            'visible in riyals' => ['<div>30 ريال</div>', $vague],
            'another currency on the line below' => ['<div>30</div><div>ر.س</div>', 'الصفحة تقول عملتين مختلفتين'],
        ];
    }

    #[DataProvider('against')]
    public function test_data_that_the_page_contradicts_is_said_to(string $body, string $say): void
    {
        $this->bootPages();
        $this->web[self::PAGE] = '<html><body><h1>كرسي</h1>' . $body . '<p>يصلك خلال يومين إلى باب البيت في كل مناطق الكويت</p><script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"كرسي","offers":{"@type":"Offer","price":"30","priceCurrency":"KWD"}}</script></body></html>';
        $this->watch(['facts' => '1']);
        $this->actingAs($this->rep)->get(route('market.pages'))->assertOk()->assertSee('price: 30 · priceCurrency: KWD')->assertSee($say);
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
