<?php

namespace Tests\Feature;

use Tests\TestCase;

/** **الرسمُ يكتب ١٢٫٣٤٥ د.ك لا ١٢٫٣٥** — الدينارُ ألفُ فلس، والأصفارُ لا تُكتب، والنسبةُ خانتان */
class ChartMoneyDigitsTest extends TestCase
{
    private function table(array $data, string $unit = ''): string
    {
        $html = (string) $this->view('lds.chart', ['labels' => array_keys($data), 'unit' => $unit,
            'series' => [['name' => 'دخل', 'data' => $data]]]);

        return substr($html, (int) strpos($html, '<details>'));     // الجدولُ وحدَه: الحمولةُ تحمل الرقمَ خاماً دوماً
    }

    public function test_جدولُ_الرسم(): void
    {
        $t = $this->table([12.345, 12.5, 1200, null], 'د.ك');
        foreach (['>12.345 د.ك<', '>12.5 د.ك<', '>1,200 د.ك<', '>—<'] as $cell) $this->assertStringContainsString($cell, $t);
        $this->assertStringContainsString('>12.345<', $this->table([12.345]), 'رسمُ المال في اللوحتين بلا وحدة');
        $this->assertStringContainsString('>33.33 ٪<', $this->table([33.33333], '٪'));
    }

    /** والسكربتُ مصدرٌ يُحرَّر بيده (`design/build.mjs` لا يولّده) — تُشغَّل دالّتُه بعينِها حيث يوجد node */
    public function test_تلميحُ_الرسم_في_السكربت(): void
    {
        $js = (string) file_get_contents(public_path('js/lds.js'));
        $this->assertSame(1, preg_match('/^  var fmt = .*$/m', $js, $fmt));
        $this->assertSame(1, preg_match('/^  function num\(.*$/m', $js, $num), 'لا دالّةَ رقمٍ واحدة في السكربت');
        $this->assertSame(0, preg_match('/fmt\.format\(s\.data/', $js), 'رقمٌ يُكتب خارج الدالّة');
        $this->assertStringContainsString('maximumFractionDigits: 3', $fmt[0]);

        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') return;
        $out = shell_exec(escapeshellarg($node) . ' -e ' . escapeshellarg($fmt[0] . "\n" . $num[0]
            . "\nconsole.log([num(12.345,'د.ك'),num(12.345,''),num(1200.5,''),num(33.33333,'٪')].join('|'))") . ' 2>&1');
        $this->assertSame('12.345|12.345|1,200.5|33.33', trim((string) $out));
    }
}
