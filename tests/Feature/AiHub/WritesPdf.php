<?php

namespace Tests\Feature\AiHub;

/** ملفّاتُ PDF صغيرةٌ تُكتب كائناً كائناً، ليُختار ما يحمله كلٌّ منها */
trait WritesPdf
{
    /** @param array<int, string> $objects */
    protected function pdf(array $objects, string $trailer = ''): string
    {
        $out = "%PDF-1.4\n";
        $at = '';
        foreach ($objects as $n => $body) {
            $at .= sprintf("%d 1\n%010d 00000 n \n", $n, strlen($out));
            $out .= "{$n} 0 obj\n{$body}\nendobj\n";
        }

        return $out . "xref\n{$at}trailer\n<< /Size " . (max(array_keys($objects)) + 1) . " {$trailer}/Root 1 0 R >>\nstartxref\n" . strlen($out) . "\n%%EOF";
    }

    protected function stream(string $dictionary, string $content): string
    {
        return "<< {$dictionary} /Length " . strlen($content) . " >>\nstream\n{$content}\nendstream";
    }

    /** ملفٌّ من صفحةٍ واحدة بمحتواها كما هو */
    protected function page(string $content, string $filter = '', string $font = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', array $more = []): string
    {
        return $this->pdf([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            3 => '<< /Type /Page /Parent 2 0 R /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>', 4 => $this->stream($filter, $content), 5 => $font] + $more);
    }

    /** صفحاتٌ بكلامها، و`null` صفحةٌ هي صورةٌ ممسوحة @param list<?string> $texts */
    protected function pages(array $texts): string
    {
        $kids = $objects = [];
        foreach ($texts as $i => $text) {
            $kids[] = (10 + 2 * $i) . ' 0 R';
            $objects[10 + 2 * $i] = '<< /Type /Page /Parent 2 0 R /Contents ' . (11 + 2 * $i) . ' 0 R /Resources << /Font << /F1 3 0 R >> /XObject << /Im1 4 0 R >> >> >>';
            $lines = $text === null ? [] : explode("\n", wordwrap($text, 90, "\n"));
            $objects[11 + 2 * $i] = $this->stream('', $text === null ? 'q 612 0 0 792 0 0 cm /Im1 Do Q' : 'BT /F1 10 Tf 40 780 Td ' . implode(' 0 -14 Td ', array_map(fn ($l) => '(' . addcslashes($l, '()\\') . ') Tj', $lines)) . ' ET');
        }

        return $this->pdf([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($texts) . ' >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>']
            + (in_array(null, $texts, true) ? [4 => $this->stream('/Type /XObject /Subtype /Image /Width 1700 /Height 2200 /Filter /DCTDecode', 'JFIF')] : []) + $objects);
    }
}
