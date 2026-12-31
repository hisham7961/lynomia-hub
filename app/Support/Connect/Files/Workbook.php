<?php

namespace App\Support\Connect\Files;

use Generator;
use XMLReader;
use ZipArchive;

/**
 * مصنَّفُ XLSX يُقرأ صفّاً صفّاً بلا مكتبة: أرشيفٌ فيه XML. لا تُحمَّل ورقةٌ في الذاكرة، ولا يُجلب شيء، ولا تعريفَ يُقرأ.
 *
 * - المعادلةُ ما كتبه برنامجُها بجانبها آخرَ مرّة، ولا تُحسب هنا. وحيث لم يكتب شيئاً فلا شيء، وليس صفراً. وخليّةُ خطأٍ كذلك.
 * - اليومُ رقمٌ في الملفّ لا يُعرف يوماً إلا من تنسيق خليّته.
 * - ملفٌّ صغيرٌ قد يصير ضخماً: يُفكّ كلُّ جزءٍ أوّلاً ويُعدّ ما خرج منه وتُطابق بصمتُه، قبل أن يُقرأ منه حرف.
 * - والساعةُ تُسأل في كلِّ حلقةٍ منه ولو لم تأتِ بصفّ، ولعدد أوراقه ونصوصه وتنسيقاته سقف.
 * - ما يدّعيه الملفُّ عن سعته (`dimension` و`spans`) لا يُسأل عنه، فلا يُحجز لادّعاءٍ مكان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Support/Tables/{TableFile,UnworkedFormulas}.php وSupport/WorkbookClaims.php؛ وكان
 * يقرأ بمكتبة OpenSpout وليست في Hub.
 */
final class Workbook
{
    /** أكثرُ من أكبر جدولٍ يؤخذ، وأقلُّ من أن يملأ قرصاً */
    private const MOST_UNPACKED = 100 * 1024 * 1024;

    private const MOST_PARTS = 4_096;

    /** أوراقٌ في مصنَّف. ولكلٍّ جزؤها: جزءٌ تشترك فيه ورقتان يُفكّ مرّةً ويُقرأ بعددهما */
    private const MOST_SHEETS = 256;

    /** نصوصٌ مشتركة، ومكانُ كلٍّ منها يُمسك ولو كان فارغاً */
    private const MOST_TEXTS = 1_000_000;

    /** تنسيقاتُ خلايا. وأكثرُ ما يكتبه Excel منها 65,490 */
    private const MOST_STYLES = 65_536;

    /** أبعدُ خليّةٍ في ورقة */
    private const LAST_COLUMN = 16_384;

    private const LAST_LINE = 1_048_576;

    /** ما يبقى من النصوص المشتركة في الذاكرة، والباقي في ملفٍّ مؤقّت */
    private const IN_MEMORY = 16 * 1024 * 1024;

    private const REMEMBERED = 10_000;

    private const PIECE = 65_536;

    /** تنسيقاتُ الأيّام والأوقات التي لا تُكتب في الملفّ لأنّها معروفة */
    private const OF_TIME = [14, 15, 16, 17, 18, 19, 20, 21, 22, 27, 28, 29, 30, 31, 36, 45, 47, 50, 51, 52, 53, 54, 55, 56, 57, 58];

    /** @var array<int, bool> رقمُ تنسيق الخليّة => أهو يومٌ أو وقت */
    private array $ofTime = [];

    /** @var resource|null */
    private $texts = null;

    /** أين يبدأ كلُّ نصٍّ مشترك: أربعُ خاناتٍ لكلٍّ منها */
    private string $places = '';

    /** @var array<int, string> */
    private array $met = [];

    /** بدايةُ العدّ 1904 في بعض ما كتبه Mac */
    private bool $is1904 = false;

    private readonly Ceiling $ceiling;

    public function __construct(private readonly string $path)
    {
        $this->ceiling = new Ceiling;
    }

    /**
     * كلُّ صفٍّ يقول شيئاً، بأوراق المصنَّف مرتّبةً كما يراها شخص.
     *
     * @return Generator<int, array{sheet: int, line: int, cells: list<string>}>
     *
     * @throws FileRefused
     */
    public function rows(): Generator
    {
        $before = libxml_use_internal_errors(true);
        libxml_clear_errors();   // ما تركه غيرُنا ليس عن هذا الملفّ

        try {
            $sheets = $this->sheets();
            foreach ($sheets as $at => $part) foreach ($this->sheet($part) as $line => $cells) yield ['sheet' => $at, 'line' => $line, 'cells' => $cells];
        } finally {
            if ($this->texts !== null) fclose($this->texts);
            [$this->texts, $this->places, $this->met, $this->ofTime] = [null, '', [], []];
            libxml_clear_errors();
            libxml_use_internal_errors($before);
        }
    }

    /**
     * يُنظر في الأجزاء كلِّها ثم يُقرأ منها ما يلزم لقراءة خليّة: التنسيقاتُ والنصوصُ المشتركة.
     *
     * @return array<int, string> جزءُ كلِّ ورقةٍ بمكانها، من واحد
     */
    private function sheets(): array
    {
        $zip = new ZipArchive;
        if ($zip->open($this->path, ZipArchive::RDONLY) !== true) throw new FileRefused(FileRefused::CUT_OFF);

        try {
            if ($zip->numFiles > self::MOST_PARTS) throw new FileRefused(FileRefused::BROKEN);
            [$parts, $texts, $styles] = $this->parts($zip);
            $long = 0;
            $names = array_filter([...$parts, $texts, $styles], static fn (?string $name): bool => $name !== null);
            foreach (array_unique($names) as $name) $long = $this->isWhole($zip, $name, $long);
        } finally {
            $zip->close();
        }
        if ($styles !== null) $this->learnStyles($styles);
        if ($texts !== null) $this->learnTexts($texts);

        return $parts;
    }

    /** @return array{0: array<int, string>, 1: ?string, 2: ?string} الأوراقُ، والنصوصُ المشتركة، والتنسيقات */
    private function parts(ZipArchive $zip): array
    {
        $targets = $types = $sheets = [];
        $long = $this->isWhole($zip, 'xl/workbook.xml', 0);
        if ($zip->locateName('xl/_rels/workbook.xml.rels') === false) throw new FileRefused(FileRefused::BROKEN);
        $this->isWhole($zip, 'xl/_rels/workbook.xml.rels', $long);

        foreach ($this->elements('xl/_rels/workbook.xml.rels', ['Relationship']) as $its) {
            $target = $its['Target'] ?? '';
            $name = str_starts_with($target, '/') ? substr($target, 1) : 'xl/' . (str_starts_with($target, './') ? substr($target, 2) : $target);
            if ($zip->locateName($name) === false) continue;
            $targets[$its['Id'] ?? ''] = $name;
            $types[basename($its['Type'] ?? '')] ??= $name;
        }
        $nth = 0;
        foreach ($this->elements('xl/workbook.xml', ['sheet', 'workbookPr']) as $its) {
            if ($its['<'] === 'workbookPr') {
                $this->is1904 = in_array($its['date1904'] ?? '0', ['1', 'true'], true);

                continue;
            }
            if (++$nth > self::MOST_SHEETS) throw new FileRefused(FileRefused::BROKEN);
            foreach ($its as $attribute => $value) if (str_ends_with($attribute, ':id') && isset($targets[$value])) $sheets[$nth] = $targets[$value];
        }
        if ($nth === 0 || count(array_unique($sheets)) !== count($sheets)) throw new FileRefused(FileRefused::BROKEN);

        return [$sheets, $types['sharedStrings'] ?? null, $types['styles'] ?? null];
    }

    /**
     * الجزءُ كلُّه يُفكّ ويُعدّ: ما زاد عن السقف وما لم تطابقه بصمتُه يُرفض به المصنَّف.
     *
     * @return int كم صار ما فُكّ من المصنَّف حتى الآن
     */
    private function isWhole(ZipArchive $zip, string $name, int $long): int
    {
        $its = $zip->statName($name);
        $part = $its === false || $long + $its['size'] > self::MOST_UNPACKED ? false : $zip->getStream($name);
        if ($part === false) throw new FileRefused(FileRefused::BROKEN);
        [$its['long'], $sum] = [0, hash_init('crc32b')];

        while (! feof($part) && ($piece = @fread($part, self::PIECE)) !== false && $piece !== '') {
            $this->ceiling->time();
            $its['long'] += strlen($piece);
            if ($long + $its['long'] > self::MOST_UNPACKED) throw new FileRefused(FileRefused::BROKEN);
            hash_update($sum, $piece);
        }
        fclose($part);
        if ($its['long'] !== $its['size'] || hash_final($sum) !== sprintf('%08x', $its['crc'] & 0xFFFFFFFF)) throw new FileRefused(FileRefused::CUT_OFF);

        return $long + $its['long'];
    }

    /** @return Generator<int, list<string>> خلايا كلِّ صفٍّ بسطره، وآخرُها آخرُ ما فيه شيء */
    private function sheet(string $part): Generator
    {
        $reader = $this->open($part);
        [$line, $goesOn] = [0, $this->next($reader)];

        try {
            while ($goesOn) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                    $goesOn = $this->next($reader);

                    continue;
                }
                $line = ($told = $reader->getAttribute('r')) === null ? $line + 1 : (int) $told;
                if ($line < 1 || $line > self::LAST_LINE) throw new FileRefused(FileRefused::BROKEN);
                $cells = $reader->isEmptyElement ? [] : $this->cells($reader, $line);
                if ($cells !== []) {
                    $all = array_fill(0, max(array_keys($cells)) + 1, '');
                    foreach ($cells as $at => $said) $all[$at] = $said;

                    yield $line => $all;
                }
                $goesOn = $this->next($reader);
            }
            $this->isRead();
        } finally {
            $reader->close();
        }
    }

    /**
     * القارئُ يقف على صفٍّ ويعود واقفاً على نهايته.
     *
     * @return array<int, string> بالعمود، ما فيه شيءٌ وحدَه
     */
    private function cells(XMLReader $reader, int $line): array
    {
        [$cells, $at, $depth] = [[], -1, $reader->depth];
        while ($this->next($reader) && ! ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c') continue;
            $at = ($place = $reader->getAttribute('r')) === null ? $at + 1 : self::column($place);
            $said = $reader->isEmptyElement ? '' : $this->cell($reader, (string) $reader->getAttribute('t'), (int) $reader->getAttribute('s'));
            if ($said === '') continue;
            if ($at >= Ceiling::MOST_COLUMNS) throw new FileRefused(FileRefused::TOO_MANY_COLUMNS, $line);
            $cells[$at] = $said;
        }

        return $cells;
    }

    private function cell(XMLReader $reader, string $type, int $style): string
    {
        [$depth, $value, $words, $isSound] = [$reader->depth, null, '', false];
        while ($this->next($reader) && ! ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === $depth)) {
            if ($reader->localName === 'rPh') $isSound = $reader->nodeType === XMLReader::ELEMENT && ! $reader->isEmptyElement;
            if ($reader->nodeType !== XMLReader::ELEMENT) continue;
            if ($reader->localName === 'v') $value = $reader->readString();
            elseif ($reader->localName === 't' && ! $isSound) $words .= $reader->readString();
        }
        if ($type === 'inlineStr') return self::text($words);
        if ($value === null || trim($value) === '') return '';

        return match ($type) {
            's' => $this->shared(trim($value)),
            'str' => self::text($value),
            'b' => trim($value) === '1' ? 'true' : 'false',
            'e' => '',
            'd' => preg_match('/^(\d{4}-\d\d-\d\d)(?:T(\d\d:\d\d:\d\d))?/', trim($value), $day) === 1 ? $day[1] . (in_array($day[2] ?? '', ['', '00:00:00'], true) ? '' : ' ' . $day[2]) : trim($value),
            default => ($this->ofTime[$style] ?? false) && is_numeric(trim($value)) ? $this->moment((float) $value) : self::number(trim($value)),
        };
    }

    /** نصٌّ من القائمة التي تشترك فيها الأوراق */
    private function shared(string $nth): string
    {
        $n = (int) $nth;
        if (isset($this->met[$n])) return $this->met[$n];
        if ($this->texts === null || preg_match('/^\d{1,9}$/D', $nth) !== 1 || strlen($this->places) < 4 * ($n + 2)) throw new FileRefused(FileRefused::BROKEN);

        [, $from, $to] = (array) unpack('V2', $this->places, 4 * $n);
        fseek($this->texts, $from);
        $said = $to === $from ? '' : (string) fread($this->texts, $to - $from);
        if (count($this->met) >= self::REMEMBERED) $this->met = [];

        return $this->met[$n] = $said;
    }

    private function learnTexts(string $part): void
    {
        $this->texts = fopen('php://temp/maxmemory:' . self::IN_MEMORY, 'w+b') ?: throw new FileRefused(FileRefused::BROKEN);
        $reader = $this->open($part);
        [$at, $words, $isSound] = [0, '', false];
        $this->places = pack('V', 0);

        while ($this->next($reader)) {
            if ($reader->localName === 'rPh') $isSound = $reader->nodeType === XMLReader::ELEMENT && ! $reader->isEmptyElement;
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 't' && ! $isSound) $words .= $reader->readString();
            $isOver = $reader->localName === 'si' && ($reader->nodeType === XMLReader::END_ELEMENT || $reader->isEmptyElement);
            if (! $isOver) continue;
            $words = self::text($words);
            if (strlen($words) > 4 * Ceiling::LONGEST_CELL) throw new FileRefused(FileRefused::CELL_TOO_LONG);
            fwrite($this->texts, $words);
            $at += strlen($words);
            if (strlen($this->places) > 4 * self::MOST_TEXTS) throw new FileRefused(FileRefused::TOO_MANY_ROWS);
            $this->places .= pack('V', $at);
            $words = '';
        }
        $this->isRead();
        $reader->close();
    }

    private function learnStyles(string $part): void
    {
        $written = [];
        $isOfCells = false;
        $reader = $this->open($part);
        while ($this->next($reader)) {
            if ($reader->localName === 'cellXfs') $isOfCells = $reader->nodeType === XMLReader::ELEMENT;
            if ($reader->nodeType !== XMLReader::ELEMENT) continue;
            if ($reader->localName === 'numFmt') $written[(int) $reader->getAttribute('numFmtId')] = self::isOfTime((string) $reader->getAttribute('formatCode'));
            if (max(count($written), count($this->ofTime)) > self::MOST_STYLES) throw new FileRefused(FileRefused::BROKEN);
            if ($isOfCells && $reader->localName === 'xf') $this->ofTime[] = $written[$its = (int) $reader->getAttribute('numFmtId')] ?? in_array($its, self::OF_TIME, true);
        }
        $this->isRead();
        $reader->close();
    }

    /** أيكتب هذا التنسيقُ يوماً أو وقتاً؟ وما بين اقتباسٍ أو قوسين كلامٌ أو لونٌ أو عملة. وعددُ ساعاتٍ `[h]` ليس وقتاً */
    private static function isOfTime(string $code): bool
    {
        $code = explode(';', $code)[0];
        if (preg_match('/\[(?:h+|m+|s+)\]/i', $code) === 1) return false;

        return preg_match('/[ymdhs]/i', (string) preg_replace(['/"[^"]*"/', '/\\\\./', '/[_*]./', '/\[[^\]]*\]/', '/General/i'], '', $code)) === 1;
    }

    /** رقمُ يومٍ منذ أوّل العدّ وكسرُه وقتُه. وما ليس من أيّام الجداول لا شيء */
    private function moment(float $days): string
    {
        if ($days < 0 || $days >= 2_958_466) return '';
        [$day, $seconds] = [(int) floor($days), (int) round(($days - floor($days)) * 86_400)];
        if ($seconds === 86_400) [$day, $seconds] = [$day + 1, 0];
        $time = $seconds === 0 ? '' : gmdate('H:i:s', $seconds);
        if ($day === 0 && ! $this->is1904) return $time;
        // قبل مارس 1900 يعدّ Excel يوماً لم يكن: 29 فبراير
        $from = $this->is1904 ? '1904-01-01' : ($day < 60 ? '1899-12-31' : '1899-12-30');

        return trim(gmdate('Y-m-d', (int) strtotime("{$from} 00:00:00 UTC") + $day * 86_400) . ' ' . $time);
    }

    /** أقصرُ ما يُقرأ العددَ نفسَه: هكذا كتبه صاحبُه، والملفُّ يحمل أحياناً ما يليه من كسر */
    private static function number(string $said): string
    {
        return match (true) {
            preg_match('/^-?(?:0|[1-9]\d{0,14})(?:\.\d{1,10})?$/D', $said) === 1 && strlen(str_replace(['-', '.'], '', $said)) <= 15 => str_contains($said, '.') ? rtrim(rtrim($said, '0'), '.') : $said,
            is_numeric($said) && is_finite((float) $said) => self::figure((float) $said),
            default => $said,
        };
    }

    /** ذيلُ الحساب بعد خمس عشرة خانة (`1234.5600000000002`) لم يكتبه أحد. وكسرٌ طويلٌ كُتب يبقى كما هو فيُردّ به سطرُه */
    public static function figure(float $is): string
    {
        [$whole, $short] = [(string) json_encode($is), (string) json_encode((float) sprintf('%.15G', $is))];

        return strlen($whole) - strlen($short) >= 3 ? $short : $whole;
    }

    /** `_x000D_` حرفٌ لا يُكتب في XML كما هو */
    private static function text(string $said): string
    {
        return trim(str_contains($said, '_x') ? (string) preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', static fn (array $one): string => (string) mb_chr((int) hexdec($one[1]), 'UTF-8'), $said) : $said);
    }

    private static function column(string $place): int
    {
        if (preg_match('/^([A-Z]{1,3})\d{1,7}$/D', $place, $its) !== 1) throw new FileRefused(FileRefused::BROKEN);
        $column = 0;
        foreach (str_split($its[1]) as $letter) $column = $column * 26 + ord($letter) - 64;

        return $column > self::LAST_COLUMN ? throw new FileRefused(FileRefused::BROKEN) : $column - 1;
    }

    /**
     * @param  list<string>  $names
     * @return Generator<int, array<string, string>> سماتُ كلِّ عنصرٍ منها، واسمُه تحت `<`
     */
    private function elements(string $part, array $names): Generator
    {
        $reader = $this->open($part);
        while ($this->next($reader)) {
            if ($reader->nodeType !== XMLReader::ELEMENT || ! in_array($reader->localName, $names, true)) continue;
            $its = ['<' => $reader->localName];
            while ($reader->moveToNextAttribute()) $its[$reader->name] = $reader->value;
            $reader->moveToElement();

            yield $its;
        }
        $this->isRead();
        $reader->close();
    }

    private function open(string $part): XMLReader
    {
        $reader = new XMLReader;

        return @$reader->open("zip://{$this->path}#{$part}", null, LIBXML_NONET | LIBXML_COMPACT) ? $reader : throw new FileRefused(FileRefused::BROKEN);
    }

    private function next(XMLReader $reader): bool
    {
        $this->ceiling->step();
        $goesOn = @$reader->read();
        // لا جدولَ يأتي بتعريفاتٍ من عنده
        if ($goesOn && ($reader->nodeType === XMLReader::DOC_TYPE || $reader->nodeType === XMLReader::ENTITY_REF)) throw new FileRefused(FileRefused::ENTITIES);

        return $goesOn;
    }

    /** بلغ آخرَه بلا خلل */
    private function isRead(): void
    {
        foreach (libxml_get_errors() as $error) if ($error->level !== LIBXML_ERR_WARNING) throw new FileRefused(FileRefused::BROKEN);
    }
}
