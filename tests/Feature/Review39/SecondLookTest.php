<?php

namespace Tests\Feature\Review39;

use App\Support\Ai\Voice\SoundLength;
use App\Support\Insights\Strategy\Market\PageDesk;
use App\Support\Insights\Strategy\Market\PageWatch;
use App\Support\Research\Extraction\PriceLines;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** المراجعةُ الثانية: ما بقي بعد الإصلاح */
class SecondLookTest extends TestCase
{
    use PageFixture;

    /** @return list<string> */
    private static function read(string $in): array
    {
        $h = "<html><body><div class=\"card\"><h3>كرسي</h3>{$in}</div></body></html>";

        return array_map(fn ($p) => "{$p['name']}={$p['amount']} «{$p['passage']}»", PriceLines::in($h, PriceLines::text($h))['prices']);
    }

    /** @return array<string, array{0: string}> */
    public static function wrong(): array
    {
        return [
            'old price with its currency, today’s with an icon (struck in an external CSS)' => ['<div class="a1">120 ر.س</div><div class="a2">99 <i class="sar-icon"></i></div>'],
            'old price with its currency, today’s number alone' => ['<div class="a1">12.000 د.ك</div><div class="a2">9.000</div>'],
            'a saving' => ['<div>99</div><div>Savings 3 KD</div>'],
            'a saving in Arabic' => ['<div>99</div><div>ستوفّر 3 د.ك</div>'],
            'an instalment' => ['<div>40</div><div>أو 4 مرات بدون فوائد 10 د.ك</div>'],
            'a from price' => ['<div>Prices start at 30 KD</div>'],
            'a from price in Arabic' => ['<div>يبدأ بـ 30 د.ك</div>'],
            'the tax itself' => ['<div>قيمة الضريبة 3 د.ك</div>'],
        ];
    }

    #[DataProvider('wrong')]
    public function test_what_is_not_the_price_is_not_offered(string $in): void
    {
        $this->assertSame([], self::read($in));
    }

    /** المدّةُ في سطرٍ تحت السعر: من يقبله لا يرى أنه شهريّ */
    public function test_a_monthly_price_says_it_is_monthly(): void
    {
        foreach (self::read('<div>10 د.ك</div><div>شهرياً</div>') as $x) $this->assertStringContainsString('شهري', $x);
        $this->addToAssertionCount(1);
    }

    /** بطاقةُ متجرٍ عاديّة */
    #[DataProvider('plain')]
    public function test_a_plain_shop_card_is_read_or_counted(string $in): void
    {
        $h = "<html><body><ul><li><h3>Chair</h3>{$in}</li></ul></body></html>";
        $got = PriceLines::in($h, PriceLines::text($h));
        $this->assertGreaterThan(0, count($got['prices']) + $got['unsure'], 'لا سعرَ ولا قولَ إن سعراً تُرك: ' . PriceLines::text($h));
    }

    /** @return array<string, array{0: string}> */
    public static function plain(): array
    {
        return ['label glued to the price' => ['<div><span>Price</span><span>KD 30.000</span></div>'], 'spaced' => ['<div><span>Price</span> <span>KD 30.000</span></div>']];
    }

    /** موقعٌ ساقطٌ عشرةَ أيّام: خمسةُ تنبيهاتٍ لا أكثر، وتُغلق حين يعود */
    public function test_ten_days_down_is_five_alerts_and_they_close(): void
    {
        $this->bootPages();
        foreach (range(1, 5) as $i) {
            $this->web["https://rival.example.test/p{$i}"] = self::html(['باقة البداية 20 د.ك شهرياً', "صفحةٌ رقمُها {$i} فيها كلامٌ كافٍ للقراءة"]);
            PageWatch::look(PageDesk::add($this->rep, (string) $this->co->id, ['url' => "https://rival.example.test/p{$i}", 'name' => "ص{$i}"])->id);
        }
        $good = $this->web;
        $bell = fn (): int => DB::table('notifications_hub')->where('text', 'like', '%تعذّرت%')->count();
        foreach (range(1, 5) as $i) $this->web["https://rival.example.test/p{$i}"] = [503, '', []];
        $this->travel(25)->hours();
        for ($h = 0; $h < 80; $h++) { $this->artisan('hub:page-watch'); $this->travel(3)->hours(); }
        $this->assertCount(5, $this->alerts('market:unread:%'));
        $people = max(1, DB::table('notifications_hub')->where('text', 'like', '%تعذّرت%')->distinct()->count('user_id'));
        $this->assertLessThanOrEqual(10 * $people, $bell(), 'فيضُ إشعارات');
        $this->web = $good;
        for ($h = 0; $h < 60; $h++) { $this->artisan('hub:page-watch'); $this->travel(3)->hours(); }
        $this->assertSame([], $this->alerts('market:unread:%'));
    }

    /** ملفٌّ في كلِّ عيّنةٍ منه ١٩٢ إطاراً: يُقاس ١١٥ ثانية، ويسمعه ffmpeg ستَّ ساعات */
    public function test_many_aac_frames_in_one_sample_are_not_two_minutes(): void
    {
        $long = SoundLength::in((string) gzdecode((string) file_get_contents(__DIR__ . '/many-frames.m4a.gz')));
        $this->assertTrue($long === null || $long > 120, 'قيس ' . $long);
    }
}
