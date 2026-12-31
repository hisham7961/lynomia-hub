<?php

namespace Tests\Feature\AiHub;

use App\Support\Ai\Sources\DocumentText;
use App\Support\Ai\Sources\Pdf\PdfObjects;
use App\Support\Documents\DocRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * نصُّ المستند كما يقرؤه الذكاء: السطرُ العربيُّ بترتيبِ قراءته، والصفحةُ برقمها، وما لم يُقرأ يُسمّى سببُه.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Ai/AttachmentReaderTest.php (قسمُ PDF)
 */
class PdfTextTest extends TestCase
{
    use WritesPdf;

    /** @var list<string> */
    private array $made = [];

    protected function tearDown(): void
    {
        foreach ($this->made as $f) @unlink($f);
        parent::tearDown();
    }

    /** @return array{status: string, kind: ?string, text: string, pages: ?int, error: ?string, each: list<string>, unread: list<int>, more: bool} */
    private function readBytes(string $bytes, string $name = 'file.pdf', int $mostPages = DocumentText::MAX_PAGES, bool $elsewhere = false): array
    {
        $this->made[] = $path = (string) tempnam(sys_get_temp_dir(), 'pdt');
        file_put_contents($path, $bytes);

        return DocumentText::read($path, $name, $mostPages, $elsewhere);
    }

    /** خطٌّ بجدولِ حروفه، كما تضمّنه برامجُ الكتابة @param list<string> $letters */
    private function arabicFont(array $letters): array
    {
        $map = '';
        foreach ($letters as $at => $l) $map .= sprintf("<%04X> <%s>\n", $at + 1, strtoupper(bin2hex((string) mb_convert_encoding($l, 'UTF-16BE', 'UTF-8'))));

        return ['<< /Type /Font /Subtype /Type0 /BaseFont /ABCDEF+Amiri /Encoding /Identity-H /DescendantFonts [6 0 R] /ToUnicode 7 0 R >>',
            [6 => '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /ABCDEF+Amiri /DW 500 >>',
                7 => $this->stream('', "begincmap\n1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n" . count($letters) . " beginbfchar\n{$map}endbfchar\nendcmap")]];
    }

    public function test_an_arabic_line_is_read_in_its_order_with_its_figures_and_brackets_whole(): void
    {
        // كما يرسمه برنامجُ كتابة: من اليسار، آخرُ حرفٍ أوّلاً، قطعةً بعد قطعةٍ من الطرفِ الأيمن، و«لأ» رسمٌ واحد
        $letters = ['ز', 'ر', 'لأ', 'ا', ' ', 'ة', 'ك', 'ش', '(', ')', '1', '2', '5', '0', ',', '.', 'د', 'غ', 'ل', 'ب', 'م', ':'];
        [$font, $more] = $this->arabicFont($letters);
        $drawn = fn (int $at, array $line) => "1 0 0 1 {$at} 700 Tm <" . implode('', array_map(fn ($l) => sprintf('%04X', (int) array_search($l, $letters, true) + 1), $line)) . '> Tj ';
        $r = $this->readBytes($this->page('BT /F1 10 Tf ' . $drawn(240, ['غ', 'ل', 'ب', 'م']) . $drawn(170, [' ', ':', '(', 'ز', 'ر', 'لأ', 'ا', ' ', 'ة', 'ك', 'ر', 'ش', ')', ' '])
            . $drawn(120, ['1', '2', ',', '5', '0', '0', '.', '5', '0', '0']) . $drawn(100, ['ك', '.', 'د', ' ']) . 'ET', '', $font, $more));

        $this->assertSame('ok', $r['status']);
        $this->assertSame('مبلغ (شركة الأرز): 12,500.500 د.ك', $r['text']);
    }

    /** ما يطبعه Hub نفسُه يعود كما كُتب، والياءُ في آخرِ الكلمة معه (خطُّه يعطيها رقماً لا يعرفه غيرُه) */
    public function test_a_document_hub_printed_itself_reads_back_as_it_was_written(): void
    {
        $lines = ['البند الثاني: تدفع الشركة على دفعتين متساويتين في أول كل شهر.', 'قيمة العقد 4,800.000 د.ك ومدته 12 شهراً حتى 31/01/2027.', 'إلى السيد علي الشمري، تحية طيبة وبعد.', 'كلًّا من الطرفين، والله الموفق.'];
        $pdf = DocRenderer::pdf('<div dir="rtl">' . implode('', array_map(fn ($l) => "<p dir=\"rtl\">{$l}</p>", $lines)) . '<p dir="rtl"><b>في مدى شهري</b></p></div>');
        $this->assertNotNull($pdf);

        $r = $this->readBytes($pdf);
        $this->assertSame('ok', $r['status']);
        $bare = fn (string $s) => preg_replace('/[\x{064B}-\x{0652}]/u', '', $s);
        $this->assertSame(array_map($bare, [...$lines, 'في مدى شهري']), array_map($bare, explode("\n", $r['text'])));
    }

    public function test_each_page_keeps_its_number_however_the_file_orders_its_objects(): void
    {
        $r = $this->readBytes($this->pdf([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [4 0 R 5 0 R] /Count 2 >>', 3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            4 => '<< /Type /Page /Parent 2 0 R /Contents 7 0 R >>', 5 => '<< /Type /Page /Parent 2 0 R /Contents 6 0 R >>',
            6 => $this->stream('', 'BT /F1 12 Tf (The second page of a synthetic paper.) Tj ET'), 7 => $this->stream('', 'BT /F1 12 Tf (The first page of a synthetic paper.) Tj ET')]));

        $this->assertSame(['The first page of a synthetic paper.', 'The second page of a synthetic paper.'], $r['each']);
        $this->assertSame(2, $r['pages']);
        $this->assertFalse($r['more']);
    }

    public function test_a_file_longer_than_the_page_limit_says_there_is_more(): void
    {
        $pdf = $this->pages(array_map(fn (int $i) => "Page number {$i} of an invented file.", range(1, 4)));

        $this->assertSame([3, true], [$this->readBytes($pdf, mostPages: 3)['pages'], $this->readBytes($pdf, mostPages: 3)['more']]);
        $this->assertSame([4, false], [$this->readBytes($pdf, mostPages: 4)['pages'], $this->readBytes($pdf, mostPages: 4)['more']]);
    }

    public function test_a_compressed_page_and_a_kerned_line_keep_their_spaces(): void
    {
        $r = $this->readBytes($this->page((string) gzcompress('BT /F1 11 Tf 72 700 Td [(Opening balance)-300(1,000.000)] TJ ET'), '/Filter /FlateDecode'));

        $this->assertSame('Opening balance 1,000.000', $r['text']);
    }

    /** خمسةٌ من شيءٍ بمئةٍ وعشرين ليست 5120. ورقمٌ مكتوبٌ في مجموعاتٍ رقمٌ واحد */
    public function test_two_figures_side_by_side_are_not_read_as_one(): void
    {
        $r = $this->readBytes($this->page('BT /F1 10 Tf 72 700 Td (5) Tj 18 0 Td (120.000) Tj 40 0 Td (KWD) Tj -58 -20 Td (12 500.000 KWD) Tj ET'));

        $this->assertSame("5\n120.000 KWD\n12 500.000 KWD", $r['text']);
    }

    public function test_a_page_that_is_one_long_piece_of_text_is_read(): void
    {
        $r = $this->readBytes($this->page((string) gzcompress('BT /F1 11 Tf 72 700 Td (' . str_repeat('Opening balance 1,000.000. ', 2000) . ') Tj ET'), '/Filter /FlateDecode'));

        $this->assertSame('ok', $r['status']);
        $this->assertGreaterThan(50000, mb_strlen($r['text']));
    }

    /** ملفٌّ صغيرٌ يُفكّ إلى أربعةٍ وستّين ميغابايت: لا يُفكّ، ولا يُسقط العملية */
    public function test_a_stream_that_would_inflate_past_the_ceiling_is_not_inflated(): void
    {
        $bomb = (string) gzcompress(str_repeat("\0", 4 * PdfObjects::MOST_INFLATED), 9);
        $this->assertLessThan(DocumentText::MAX_BYTES, strlen($bomb));
        $pdf = $this->page($bomb, '/Filter /FlateDecode');
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $r = $this->readBytes($pdf);

        $this->assertSame(['failed', 'UNOPENED', ''], [$r['status'], $r['error'], $r['text']]);
        $this->assertLessThan(3 * PdfObjects::MOST_INFLATED, memory_get_peak_usage() - $before);
    }

    /** ومجارٍ كثيرةٌ كلٌّ منها تحت الحدِّ هي القنبلةُ نفسُها */
    public function test_many_streams_under_the_ceiling_stop_at_a_total(): void
    {
        $one = $this->stream('/Filter /FlateDecode', (string) gzcompress(str_repeat(' ', PdfObjects::MOST_INFLATED - 1), 1));
        $file = new PdfObjects($this->pdf(array_fill(1, 6, $one)));
        $opened = array_filter(range(1, 6), fn (int $n) => $file->stream($n) !== null);

        $this->assertSame([1, 2, 3, 4], array_values($opened));
    }

    /** ما رُدّ لأنّه فوق الحدِّ كُلِّف فكُّه، فيُحسب: خمسةٌ منها يُغلق بعدها البابُ على السليم */
    public function test_streams_refused_at_the_ceiling_are_counted_too(): void
    {
        $over = $this->stream('/Filter /FlateDecode', (string) gzcompress(str_repeat(' ', 2 * PdfObjects::MOST_INFLATED), 1));
        $zeros = $this->stream('/Filter /ASCII85Decode', str_repeat('z', intdiv(PdfObjects::MOST_INFLATED, 4)) . '~>');
        $sound = $this->stream('/Filter /ASCII85Decode', 'z87cURDZ~>');
        $file = new PdfObjects($this->pdf([1 => $sound, 2 => $over, 3 => $zeros, 4 => $over, 5 => $zeros, 6 => $over, 7 => $sound]));

        $this->assertSame("\0\0\0\0Hello", $file->stream(1));
        foreach (range(2, 7) as $n) $this->assertTrue($file->stream($n) === null, "فُتح المجرى {$n}");
    }

    /** ما يُكتب في نموذجٍ (ترويسة، ختم، ملحق) يُقرأ في مكانه وبخطِّه، ونموذجٌ داخلَه بخطِّ من يحمله. ثم يعود الخطُّ والمكانُ إلى الصفحة */
    public function test_words_inside_forms_are_read_where_they_stand(): void
    {
        [$font, $more] = $this->arabicFont(['د', 'ق', 'ع', 'ن', 'م']);      // هما الكائنان 6 و7
        $pdf = $this->page('/F1 10 Tf BT 72 700 Td (Total due) Tj ET /Amount Do /Stamp Do BT 72 500 Td (Page ends here) Tj ET', more: $more + [
            8 => $this->stream('/Type /XObject /Subtype /Form /Matrix [1 0 0 1 120 700] /Resources << /Font << /F1 5 0 R >> >>', 'BT /F1 10 Tf (4,120.750 KWD) Tj ET'),
            9 => $this->stream('/Type /XObject /Subtype /Form /Matrix [1 0 0 1 72 600] /Resources << /Font << /F1 10 0 R >> /XObject << /Inner 11 0 R >> >>',
                'BT /F1 10 Tf <000100020003> Tj ET 1 0 0 1 0 -20 cm /Inner Do'),
            10 => $font, 11 => $this->stream('/Type /XObject /Subtype /Form', 'BT /F1 10 Tf <00040005> Tj ET')]);
        $r = $this->readBytes(str_replace('/F1 5 0 R >> >> >>', '/F1 5 0 R >> /XObject << /Amount 8 0 R /Stamp 9 0 R >> >> >>', $pdf));

        $this->assertSame("Total due 4,120.750 KWD\nعقد\nمن\nPage ends here", $r['text']);
        $this->assertSame(['ok', [], false], [$r['status'], $r['unread'], $r['more']]);
    }

    /** ونموذجٌ يرسم نفسَه يقف عند حدِّه، وصفحتُه تُسمّى لأن فيها ما لم يُفتح */
    public function test_a_form_that_draws_itself_stops_and_its_page_is_named(): void
    {
        $pdf = $this->page('BT /F1 10 Tf 72 700 Td (The fee of this invented agreement is forty a month.) Tj ET /X Do', more: [
            6 => $this->stream('/Type /XObject /Subtype /Form /Resources << /XObject << /X 6 0 R >> >>', str_repeat('/X Do ', 3))]);
        $r = $this->readBytes(str_replace('/F1 5 0 R >> >> >>', '/F1 5 0 R >> /XObject << /X 6 0 R >> >> >>', $pdf));

        $this->assertSame(['ok', 'The fee of this invented agreement is forty a month.', [1], false], [$r['status'], $r['text'], $r['unread'], $r['more']]);
    }

    public function test_a_scanned_file_is_said_to_be_pictures_not_an_empty_document(): void
    {
        $r = $this->readBytes($this->pages([null]));

        $this->assertSame(['scanned', '', 1], [$r['status'], $r['text'], $r['pages']]);
    }

    /** رسمٌ أثقلُ من حدِّنا وبعده كلام: وقفنا قبله، فلا يُقال إن الملفَّ صورٌ بلا نصّ */
    public function test_a_file_we_stopped_reading_is_not_called_pictures(): void
    {
        $drawing = str_repeat('/X Do ', 2 * 1024 * 1024) . 'BT /F1 10 Tf 72 700 Td (The fee is forty a month.) Tj ET';
        $r = $this->readBytes($this->page((string) gzcompress($drawing, 1), '/Filter /FlateDecode'));

        $this->assertSame(['failed', 'UNOPENED', ''], [$r['status'], $r['error'], $r['text']]);
    }

    public function test_a_scanned_page_among_written_ones_is_named(): void
    {
        $r = $this->readBytes($this->pages(['The fee of this invented agreement is forty a month, and it is paid on the first day of each month.', null, 'The second party may end this agreement with a notice of sixty days, in writing, to the address above.']));

        $this->assertSame(['ok', [2], 3], [$r['status'], $r['unread'], $r['pages']]);
    }

    public static function packings(): iterable
    {
        yield 'ضغطٌ لا نفكّه' => ['/LZWDecode', fn (string $w) => $w];
        yield 'ومرشّحانِ أحدُهما مجهول' => ['[/FlateDecode /RunLengthDecode]', fn (string $w) => (string) gzcompress($w)];
    }

    #[DataProvider('packings')]
    public function test_a_page_that_cannot_be_opened_is_named_and_the_file_is_not_called_whole(string $filter, callable $packed): void
    {
        $font = '/Resources << /Font << /F1 7 0 R >> >>';
        $said = fn (string $w) => "BT /F1 12 Tf 50 700 Td ({$w}) Tj ET";
        $r = $this->readBytes($this->pdf([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R 4 0 R] /Count 2 >>',
            3 => "<< /Type /Page /Parent 2 0 R {$font} /Contents 5 0 R >>", 4 => "<< /Type /Page /Parent 2 0 R {$font} /Contents 6 0 R >>",
            5 => $this->stream('', $said('The fee of this invented agreement is forty a month.')), 6 => $this->stream("/Filter {$filter}", $packed($said('The fee is ninety from the second year.'))),
            7 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>']));

        $this->assertStringContainsString('forty a month', $r['text']);
        $this->assertStringNotContainsString('ninety', $r['text']);
        $this->assertSame([2], $r['unread']);
    }

    /** ضغطٌ قديمٌ لا يفتحه قارئُنا: تقرؤه الأوامرُ بالآخر، إلا العربيَّ فهو يعيده مقلوباً. ومن ينتظر لا يُجرَّب له */
    public function test_an_old_filter_is_read_elsewhere_and_never_arabic_backwards(): void
    {
        $hex = fn (string $content) => strtoupper(bin2hex($content)) . '>';
        $old = $this->page($hex('BT /F1 12 Tf 72 700 Td (Total due 4,120.750 KWD) Tj ET'), '/Filter /ASCIIHexDecode');
        $r = $this->readBytes($old, elsewhere: true);
        $this->assertSame('ok', $r['status']);
        $this->assertStringContainsString('4,120.750', $r['text']);
        $r = $this->readBytes($old);
        $this->assertSame(['failed', 'UNOPENED', ''], [$r['status'], $r['error'], $r['text']]);

        [$font, $more] = $this->arabicFont(['د', 'ق', 'ع']);
        $r = $this->readBytes($this->page($hex('BT /F1 12 Tf 72 700 Td <000100020003> Tj ET'), '/Filter /ASCIIHexDecode', $font, $more), elsewhere: true);
        $this->assertSame(['failed', 'UNOPENED', ''], [$r['status'], $r['error'], $r['text']]);
    }

    /** ملفّاتٌ صغيرةٌ كلٌّ منها يضاعف العملَ أو الذاكرةَ من بابٍ آخر */
    public static function hostile(): iterable
    {
        $mb = 1024 * 1024;
        $flate = '/Filter /FlateDecode';
        $gz = fn (string $s) => (string) gzcompress($s, 1);
        yield 'سطرٌ من ملايين الحروف' => [fn (self $t) => $t->page($gz('BT /F1 9 Tf (' . str_repeat('a', 12 * $mb) . ') Tj ET'), $flate)];
        yield 'ملايينُ السطور' => [fn (self $t) => $t->page($gz('BT /F1 9 Tf ' . str_repeat("T*(a)Tj ", $mb) . 'ET'), $flate)];
        yield 'أوامرُ لا تقول شيئاً' => [fn (self $t) => str_replace('/Contents 4 0 R', '/Contents [4 0 R 4 0 R 4 0 R 4 0 R]', $t->page($gz('BT /F1 9 Tf ' . str_repeat('()Tj ', 3 * $mb) . 'ET'), $flate))];
        yield 'نصٌّ لا يُغلق وفيه أقواس' => [fn (self $t) => $t->page($gz('BT (' . str_repeat('\\(', 4 * $mb)), $flate)];
        yield 'سطرٌ من ملايين الأرقام' => [fn (self $t) => $t->page($gz('BT [' . str_repeat('1 ', 4 * $mb) . '] TJ ET'), $flate)];
        yield 'أجزاءٌ معلَّمةٌ لا تُغلق' => [fn (self $t) => $t->page($gz('BT ' . str_repeat('/P BMC ', 20000) . str_repeat('(a)Tj ', 200000)), $flate)];
        yield 'أجزاءٌ تقول كلاماً ولا تُغلق' => [fn (self $t) => $t->page($gz('BT ' . str_repeat('/P<</ActualText(a)>>BDC ', 600000)), $flate)];
        yield 'حالاتٌ محفوظةٌ لا تُستعاد' => [fn (self $t) => $t->page($gz(str_repeat('q 1 0 0 1 0 0 cm ', 900000)), $flate)];
        yield 'أصفارٌ كُتبت حروفاً' => [fn (self $t) => $t->page(str_repeat('z', 6 * $mb) . '~>', '/Filter /ASCII85Decode')];
        yield 'خطٌّ يكتب المدى نفسَه' => [fn (self $t) => $t->page('BT /F1 9 Tf <0041> Tj ET', '', '<< /Type /Font /Subtype /Type0 /ToUnicode 6 0 R >>',
            [6 => $t->stream('', 'beginbfrange ' . str_repeat("<0000> <EA60> <0000>\n", 20000) . 'endbfrange')])];
        yield 'عروضٌ تُعاد' => [fn (self $t) => $t->page('BT /F1 9 Tf <0041> Tj ET', '', '<< /Type /Font /Subtype /Type0 /DescendantFonts [<< /W [' . str_repeat('0 60000 1 ', 40000) . '] >>] >>')];
        yield 'خطوطٌ لكلٍّ منها الجدولُ نفسُه' => [function (self $t) use ($gz) {
            $map = $gz('beginbfchar ' . implode("\n", array_map(fn ($i) => sprintf('<%04X> <0041>', $i), range(1, 60000))) . ' endbfchar');
            $says = $fonts = '';
            $more = [6 => $t->stream('/Filter /FlateDecode', $map)];
            for ($i = 100; $i < 1100; $i++) {
                $more[$i] = "<< /Type /Font /Subtype /Type0 /ToUnicode 6 0 R /N {$i} >>";
                $fonts .= "/F{$i} {$i} 0 R ";
                $says .= "/F{$i} 9 Tf <0041> Tj ";
            }

            return str_replace('/F1 5 0 R', $fonts, $t->page("BT {$says}ET", '', more: $more));
        }];
        yield 'مراجعُ كثيرةٌ إلى كائنٍ كبير' => [fn (self $t) => $t->pdf([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Kids [3 0 R] >>', 3 => '<< /Type /Page /Contents 4 0 R >>', 4 => $t->stream('', 'BT (hello) Tj ET'),
            6 => '<< ' . str_repeat('a b c ', 600000) . '>>', 7 => '<< /Type /Font ' . str_repeat('/A 6 0 R ', 300000) . '>>'])];
        yield 'شجرةٌ من فروعٍ خالية' => [fn (self $t) => $t->pdf([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Kids [' . implode(' ', array_map(fn ($i) => "{$i} 0 R", range(10, 60000))) . '] >>'] + array_fill(10, 59991, '<< /Kids [] >>'))];
        yield 'نماذجُ لا وجودَ لها' => [fn (self $t) => str_replace('/F1 5 0 R >>', '/F1 5 0 R >> /XObject << ' . str_repeat('/Y 6 0 R ', 40000) . '>>', $t->page($gz(str_repeat('/X Do ', 2 * $mb)), $flate))];
        yield 'فهرسٌ يعطي المكانَ نفسَه لألفِ كائن' => [function (self $t) use ($mb) {
            $at = '';
            for ($i = 0; $i < 400; $i++) $at .= (100 + 2 * $i) . ' 1 ' . (101 + 2 * $i) . ' ' . 8 * $mb . ' ';

            return $t->pdf([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Kids [] >>', 3 => $t->stream('/Type /ObjStm /First ' . strlen($at) . ' /Filter /FlateDecode', (string) gzcompress($at . str_repeat('x', 8 * $mb), 1))]);
        }];
    }

    #[DataProvider('hostile')]
    public function test_a_small_file_cannot_take_the_time_or_the_memory(\Closure $file): void
    {
        $bytes = $file($this);
        $this->assertLessThan(DocumentText::MAX_BYTES, strlen($bytes));
        $path = $this->made[] = (string) tempnam(sys_get_temp_dir(), 'pdt');
        file_put_contents($path, $bytes);
        unset($bytes);
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        // زمنُ المعالج لا زمنُ الساعة: جهازٌ مزدحمٌ يُبطئ القراءةَ ولا يزيد عملَها
        $cpu = fn () => ($u = getrusage())['ru_utime.tv_sec'] + $u['ru_stime.tv_sec'] + ($u['ru_utime.tv_usec'] + $u['ru_stime.tv_usec']) / 1e6;
        $started = $cpu();

        $r = DocumentText::read($path, 'file.pdf');

        $this->assertLessThan(100 * 1024 * 1024, memory_get_peak_usage() - $before, $r['status']);
        $this->assertLessThan(12, $cpu() - $started, $r['status']);
    }

    public function test_a_locked_file_a_font_without_its_table_and_a_false_pdf_are_told_apart(): void
    {
        $locked = $this->pdf([1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>', 3 => '<< /Type /Page /Parent 2 0 R >>'], '/Encrypt 9 0 R ');
        $this->assertSame(['failed', 'ENCRYPTED'], [$this->readBytes($locked)['status'], $this->readBytes($locked)['error']]);

        // رموزُ خطٍّ لا جدولَ له: ليست كلاماً فلا تُنقل كأنّها هو
        $r = $this->readBytes($this->page('BT /F1 12 Tf 72 700 Td (' . implode('', array_map('chr', range(1, 24))) . ') Tj ET', '', '<< /Type /Font /Subtype /TrueType /BaseFont /ABCDEF+Calibri >>'));
        $this->assertSame(['failed', 'NO_MAP', ''], [$r['status'], $r['error'], $r['text']]);

        $this->assertSame('failed', $this->readBytes('Hello, this is not a PDF.')['status']);

        $map = $this->stream('', "begincmap\n3 beginbfchar\n<01> <0054>\n<02> <006F>\n<03> <0074>\nendbfchar\nendcmap");
        $this->assertSame('Tot', $this->readBytes($this->page("BT /F1 12 Tf 72 700 Td (\x01\x02\x03) Tj ET", '', '<< /Type /Font /Subtype /TrueType /BaseFont /ABCDEF+Calibri /ToUnicode 6 0 R >>', [6 => $map]))['text']);
    }

    public function test_plain_text_is_read_in_its_encoding_and_bytes_that_are_not_text_are_refused(): void
    {
        $said = "المبلغ: 1,200.000 د.ك\nالعميل: شركة الخليج";
        $this->assertSame($said, $this->readBytes("\xFF\xFE" . mb_convert_encoding($said, 'UTF-16LE', 'UTF-8'), 'export.txt')['text']);
        $this->assertSame($said, $this->readBytes("\xEF\xBB\xBF" . $said, 'export.csv')['text']);
        $this->assertSame($said, $this->readBytes((string) iconv('UTF-8', 'WINDOWS-1256', $said), 'old.csv')['text']);

        mt_srand(7);
        $noise = '';
        for ($i = 0; $i < 4000; $i++) $noise .= chr(mt_rand(0, 255));
        $r = $this->readBytes($noise, 'photo.txt');
        $this->assertSame(['failed', 'NOT_TEXT', ''], [$r['status'], $r['error'], $r['text']]);

        $this->assertTrue($this->readBytes(str_repeat("سطرٌ من ملفٍّ طويل\n", 20000), 'long.txt')['more']);
        $this->assertFalse($this->readBytes($said, 'short.txt')['more']);
    }
}
