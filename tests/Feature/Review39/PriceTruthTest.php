<?php

namespace Tests\Feature\Review39;

use App\Support\Insights\Strategy\Market\PageFinds;
use App\Support\Research\Extraction\PriceLines;
use Tests\Feature\Strategy\PageFixture;
use Tests\TestCase;

/** (C-051) سعرٌ يُنسب إلى غير صنفه، أو سعرٌ مشطوب، أو عملةٌ خُمّنت */
class PriceTruthTest extends TestCase
{
    use PageFixture;

    /** المشطوبُ والجديدُ كلاهما أمام القارئ، واسمُ الصنف معهما */
    public function test_a_crossed_out_price_is_shown_beside_the_new_one(): void
    {
        $lines = PriceLines::lines(PriceLines::text('<body><div class="card"><h3>عطر العود</h3><div><del>10 د.ك</del></div><div><ins>8 د.ك</ins></div></div></body>'));
        $this->assertSame([1 => ['line' => '10 د.ك', 'before' => ['عطر العود'], 'after' => ['8 د.ك']], 2 => ['line' => '8 د.ك', 'before' => ['عطر العود', '10 د.ك'], 'after' => []]], $lines);
    }

    /** السعرُ فوق اسمه: يُرى ما قبله وما بعده، فلا يُنسب إلى غيره */
    public function test_a_price_above_its_name_is_shown_with_both_names(): void
    {
        $lines = PriceLines::lines(PriceLines::text('<body><h2>منتجاتنا</h2><div><p>10 د.ك</p><p>قهوة عربية</p></div><div><p>12 د.ك</p><p>شاي أخضر</p></div></body>'));
        $this->assertSame(['line' => '12 د.ك', 'before' => ['10 د.ك', 'قهوة عربية'], 'after' => ['شاي أخضر']], $lines[3]);
    }

    /** أرقامٌ عربيةٌ وفواصلُها: يُعرض سطرُها حرفاً */
    public function test_arabic_digits_are_read(): void
    {
        $this->assertSame(['باقة النمو ١٢٬٥٠٠٫٥٠٠ د.ك'], array_column(PriceLines::lines(PriceLines::text('<body><p>باقة النمو ١٢٬٥٠٠٫٥٠٠ د.ك</p></body>')), 'line'));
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
