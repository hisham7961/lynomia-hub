<?php

namespace Tests\Feature\Review39;

use App\Support\Ai\Voice\SoundLength;
use Tests\TestCase;

/** طولُ التسجيل من صوته، لا من رقمٍ كتبه العميلُ في رأس الملف */
class SoundTest extends TestCase
{
    private function long(string $bytes): ?float
    {
        file_put_contents($at = (string) tempnam(sys_get_temp_dir(), 'v39'), $bytes);
        try { return SoundLength::of($at); } finally { unlink($at); }
    }

    public function test_wav_header_that_lies_about_its_rate(): void
    {
        // ٨٠٠٠ عيّنةٍ في الثانية × بايت × ٦٠٠ ثانية، ورأسُه يقول إن الثانيةَ مليونُ بايت
        $s = $this->long('RIFF' . pack('V', 0) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 1000000, 1, 8) . 'data' . pack('V', 0) . str_repeat("\x80", 8000 * 600));
        $this->assertTrue($s === null || $s > 120, "عشرُ دقائق تُقرأ {$s} ثانية");
    }

    public function test_mp4_header_that_lies_while_its_sample_table_does_not(): void
    {
        $box = fn (string $t, string $b) => pack('N', 8 + strlen($b)) . $t . $b;
        // stts: ٦٠٠٠٠ عيّنة × ٢٠ من ألف = ١٢٠٠ ثانية. وmdhd وmvhd يقولان ٥
        $stts = $box('stts', pack('NNNN', 0, 1, 60000, 20));
        $h = fn (string $t) => $box($t, pack('NNNNN', 0, 0, 0, 1000, 5000) . str_repeat("\0", 80));
        $s = $this->long($box('ftyp', 'M4A ' . pack('N', 0)) . $box('moov', $h('mvhd') . $box('trak', $box('tkhd', pack('NNNN', 0, 0, 0, 1) . str_repeat("\0", 60)) . $box('mdia', $h('mdhd') . $box('minf', $box('stbl', $stts))))) . $box('mdat', str_repeat('x', 5000)));
        $this->assertTrue($s === null || $s > 120, "عشرون دقيقة تُقرأ {$s} ثانية");
    }
}
