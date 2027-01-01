<?php

namespace Tests\Feature;

use App\Support\Money\Figure;
use App\Support\Money\ShortAmount;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** **قاعدةٌ واحدةٌ للمبلغ المختصر** (F-002): الحالاتُ نفسُها في PHP وفي سكربت الويب، والتطبيقُ يقرأ الملفَّ نفسَه */
class ShortAmountTest extends TestCase
{
    /** @return list<array{amount: string, decimals: int, short: string}> */
    private static function cases(): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/money/short-amounts.json')), true, 512, JSON_THROW_ON_ERROR)['cases'];
    }

    public function test_الحالاتُ_على_الخادم(): void
    {
        $this->assertGreaterThan(30, count(self::cases()));
        foreach (self::cases() as $c) $this->assertSame($c['short'], ShortAmount::text($c['amount'], $c['decimals']), "{$c['amount']} بـ{$c['decimals']}");
    }

    public function test_والحالاتُ_نفسُها_في_السكربت(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') $this->markTestSkipped('لا node هنا');
        $js = (string) file_get_contents(public_path('js/lds.js'));
        $this->assertSame(1, preg_match('~/\* short:من \*/(.*?)/\* short:إلى \*/~s', $js, $m), 'القاعدةُ بين علامتيها في السكربت');
        $file = tempnam(sys_get_temp_dir(), 'short') . '.js';
        file_put_contents($file, $m[1] . "\nconst d = JSON.parse(require('fs').readFileSync(process.argv[2], 'utf8')).cases;"
            . "\nconst t = (v, c) => { const p = shortParts(v, c.decimals); return (p.about ? 'نحو ' : '') + p.number + (p.unit ? ' ' + p.unit : ''); };"
            . "\nconsole.log(JSON.stringify({ text: d.map((c) => t(c.amount, c)), number: d.map((c) => t(Number(c.amount), c)), ticks: ['0', '0.25', '2500', '250000', '-1250000'].map((v) => short(Number(v))) }));");
        $out = json_decode((string) shell_exec(escapeshellarg($node) . ' ' . escapeshellarg($file) . ' ' . escapeshellarg(base_path('tests/Fixtures/money/short-amounts.json')) . ' 2>&1'), true);
        @unlink($file);
        $this->assertIsArray($out);
        foreach (self::cases() as $i => $c) {
            $this->assertSame($c['short'], $out['text'][$i], "نصّاً: {$c['amount']} بـ{$c['decimals']}");
            $this->assertSame($c['short'], $out['number'][$i], "عدداً: {$c['amount']} بـ{$c['decimals']}");
        }
        $this->assertSame(array_map(fn (string $v) => ShortAmount::tick($v), ['0', '0.25', '2500', '250000', '-1250000']), $out['ticks'], 'وعلاماتُ المحور كعلامات الخادم');
    }

    public function test_علاماتُ_المحور_بلا_أصفارٍ_زائدة(): void
    {
        $bare = fn (string $v) => str_replace(["\u{2066}", "\u{2069}"], '', ShortAmount::tick($v));
        $this->assertSame(['0', '0.25', '2,500', '1.5', '10 ألف', '−1.25 مليون'], array_map($bare, ['0', '0.250', '2500.000', '1.50', '10000', '-1250000']));
    }

    /** البطاقةُ تختصر وتكتب الكاملَ تحتها، فلا يلزم مرورٌ بفأرةٍ ولا لمسٌ ليُعرف */
    public function test_البطاقةُ_تحمل_المبلغَ_الكامل(): void
    {
        $this->assertSame('<span class="fig sh">نحو <bdi dir="ltr">2</bdi> مليون <small>د.ك</small> <small class="ex"><bdi dir="ltr">1,999,999.000</bdi></small></span>', Figure::amount('1999999', 'د.ك')->card()->toHtml());
        $this->assertSame('نحو 2 مليون د.ك (1,999,999.000)', Figure::amount('1999999', 'د.ك')->card()->text());
        $this->assertSame('<span class="fig sh">نحو <bdi dir="ltr">+12.35</bdi> ألف <small>USD</small> <small class="ex"><bdi dir="ltr">+12,345.68</bdi></small></span>', Figure::amount('12345.678', 'USD', signed: true)->card()->toHtml());
        // ما لا يقصر يبقى كما هو، والمجهولُ مجهول
        $this->assertSame(Figure::amount('9999.5', 'د.ك')->toHtml(), Figure::amount('9999.5', 'د.ك')->card()->toHtml());
        $this->assertSame('غير معلوم: لا سعر', Figure::amount(null, 'د.ك', 'لا سعر')->card()->text());
        // والتقديرُ والمدى يحملان كلمتَهما
        $this->assertStringContainsString('تقدير: من متوسط', Figure::amount('50000', 'د.ك')->estimated('من متوسط')->card()->toHtml());
        $this->assertSame('بين 50 ألف ونحو 1.23 مليون د.ك (50,000.000 إلى 1,234,567.000)', Figure::range('50000', '1234567', 'د.ك')->card()->text());
        $this->assertStringContainsString('<bdi dir="ltr">−50</bdi> ألف', Blade::render('@card($v, "د.ك")', ['v' => '-50000']));
        $this->assertStringContainsString('غير معلوم <small>لا سعر</small>', Blade::render('@card(null, "د.ك", "لا سعر")'));
    }

    public function test_الأرقامُ_المجرّدةُ_في_الجداول_لا_تكتب_المجهولَ_شرطة(): void
    {
        $this->assertSame('غير معلوم', Figure::digits(null));
        $this->assertSame('1,999,999.000', Figure::digits('1999999.000'), 'والجدولُ لا يختصر');
        $this->assertSame('+5.00', Figure::digits('5.00', true));
        $this->assertSame('−5.00', Figure::digits('-5.00'));
    }
}
