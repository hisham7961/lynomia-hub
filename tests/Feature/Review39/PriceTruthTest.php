<?php

namespace Tests\Feature\Review39;

use App\Support\Ai\Sources\SiteReader;
use App\Support\Insights\Strategy\Market\PageFinds;
use App\Support\Research\Extraction\PriceLines;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** (C-051) سعرٌ يُنسب إلى غير صنفه، أو سعرٌ مشطوب، أو عملةٌ خُمّنت */
class PriceTruthTest extends TestCase
{
    use PageFixture;

    /** @return list<string> */
    private function read(string $html): array
    {
        return array_map(fn ($p) => "{$p['name']}={$p['amount']} {$p['currency']}", PriceLines::in($html, SiteReader::text($html))['prices']);
    }

    public function test_a_crossed_out_price_is_not_offered_as_the_price(): void
    {
        $got = $this->read('<body><div class="card"><h3>عطر العود</h3><div><del>10 د.ك</del></div><div><ins>8 د.ك</ins></div></div></body>');
        $this->assertNotContains('عطر العود=10.000 KWD', $got, 'السعرُ القديمُ المشطوبُ عُرض سعراً: ' . json_encode($got, JSON_UNESCAPED_UNICODE));
    }

    public function test_price_above_the_name_is_not_given_to_the_product_before_it(): void
    {
        $got = $this->read('<body><h2>منتجاتنا</h2><div><p>10 د.ك</p><p>قهوة عربية</p></div><div><p>12 د.ك</p><p>شاي أخضر</p></div></body>');
        $this->assertNotContains('قهوة عربية=12.000 KWD', $got, 'سعرُ الشاي نُسب إلى القهوة: ' . json_encode($got, JSON_UNESCAPED_UNICODE));
    }

    public function test_another_dollar_is_not_the_american_one(): void
    {
        $got = $this->read('<body><p>باقة النمو 45 دولار كندي</p></body>');
        $this->assertNotContains('USD', array_map(fn ($x) => substr($x, -3), $got), json_encode($got, JSON_UNESCAPED_UNICODE));
    }

    public function test_a_range_is_not_one_price(): void
    {
        $got = $this->read('<body><p>باقة النمو 10 - 20 د.ك</p></body>');
        $this->assertSame([], $got, json_encode($got, JSON_UNESCAPED_UNICODE));
    }

    public function test_thousands_split_by_a_space_do_not_lose_their_thousands(): void
    {
        $got = $this->read('<body><p>باقة النمو 1 200 د.ك</p></body>');
        $this->assertSame([], array_filter($got, fn ($x) => str_contains($x, '=200.000')), json_encode($got, JSON_UNESCAPED_UNICODE));
    }

    /** أرقامٌ عربيةٌ وفواصلُها: يُعرض سطرُها حرفاً، ولا يُقرأ منه سعر */
    public function test_arabic_digits_are_read(): void
    {
        $h = '<body><p>باقة النمو ١٢٬٥٠٠٫٥٠٠ د.ك</p></body>';
        $this->assertSame([[], ['باقة النمو ١٢٬٥٠٠٫٥٠٠ د.ك']], [$this->read($h), array_column(PriceLines::lines(PriceLines::text($h)), 'line')]);
    }

    public function test_a_page_that_now_leads_elsewhere_in_its_site_takes_its_prices_with_it(): void
    {
        $this->bootPages();
        $this->travelTo('2027-03-01 10:00:00');
        $this->web[self::PAGE] = self::product('باقة النمو', '45', 'باقة النمو 45 د.ك');
        $p = $this->watch(['facts' => '1']);
        $shown = fn () => array_merge(...array_map(fn ($v) => [...$v['stated'], ...array_column($v['lines'], 'line')], PageFinds::of($this->rep, [$p->id])[$p->id]['versions']));
        $this->assertCount(2, $shown());
        $this->web[self::PAGE] = [302, '', ['Location' => '/home']];
        $this->web['https://rival.example.test/home'] = self::html(['أهلاً بكم في متجرنا الجديد، أغلقنا صفحة الباقات القديمة']);
        $this->travelTo('2027-03-03 10:00');
        $this->artisan('hub:page-watch')->assertExitCode(0);
        $this->assertSame([], $shown(), 'أسعارٌ لم تعد الصفحةُ تقولها ما زالت تُعرض');
    }
}
