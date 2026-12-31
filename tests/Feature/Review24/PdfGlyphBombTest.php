<?php

namespace Tests\Feature\Review24;

use App\Support\Ai\Sources\DocumentText;
use Tests\Feature\AiHub\WritesPdf;
use Tests\TestCase;

/** حدُّ قارئ PDF على ما يُفكّ من الضغط، لا على ما تتضاعف إليه خريطةُ الحروف (`ToUnicode`) */
class PdfGlyphBombTest extends TestCase
{
    use WritesPdf;

    public function test_ملفُّ_PDF_من_كيلوبايتاتٍ_يبتلع_مئاتِ_الميغابايت_فيُسقط_العمليّة(): void
    {
        // رمزٌ واحدٌ خريطتُه خمسون ألفَ حرف، ويُكتب أربعةَ آلاف مرة
        $map = '1 begincodespacerange <0000> <FFFF> endcodespacerange 1 beginbfchar <0041> <' . str_repeat('0061', 50000) . '> endbfchar endcmap';
        $z = fn (string $c) => $this->stream('/Filter /FlateDecode', gzcompress($c, 9));
        $bytes = $this->page('', font: '<< /Type /Font /Subtype /Type0 /BaseFont /X /Encoding /Identity-H /DescendantFonts [6 0 R] /ToUnicode 7 0 R >>', more: [
            6 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /X >>', 7 => $z($map), 8 => $z('BT /F1 10 Tf 40 700 Td ' . str_repeat('<' . str_repeat('0041', 200) . '> Tj ', 20) . ' ET')]);
        $bytes = str_replace('/Contents 4 0 R', '/Contents 8 0 R', $bytes);
        $this->assertLessThan(5000, strlen($bytes));
        $path = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($path, $bytes);
        try {
            memory_reset_peak_usage();
            $was = memory_get_usage();
            DocumentText::read($path, 'عقد.pdf', 100);
            $this->assertLessThan(64, intdiv(memory_get_peak_usage() - $was, 1048576), 'ميغابايت لملفٍّ من ' . strlen($bytes) . ' بايت');
        } finally {
            unlink($path);
        }
    }
}
