<?php

namespace App\Support\Ai\Sources\Pdf;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Attachments/Readers/Pdf/PdfObjects.php
 *
 * كائناتُ ملفِّ PDF بأرقامها أينما وضعها الملفّ: البرامجُ الحديثة تضع الصغيرَ منها في مجاري مضغوطة. وما كُتب مرّتين
 * فالأخيرُ هو المعتمد (برنامجٌ حفظ ما تغيّر وحدَه).
 *
 * والملفُّ من غيرِنا: لكلِّ ما يُعاد أو يتضاعف حدٌّ هنا وفي `PageWords` و`PdfFont`، فلا يُطيل ملفٌّ صغيرٌ القراءةَ ولا يملأ الذاكرة.
 */
final class PdfObjects
{
    /**
     * أكبرُ ما يُفكّ إليه مجرىً واحد. ملفٌّ من عشرة ميغابايت قد يحمل مجرىً يُفكّ إلى عشرة غيغابايت فيُسقط العملية؛
     * وما جاوز الحدَّ يُعامَل كمرشّحٍ لا نعرفه: لا تُقرأ صفحتُه، ويُقال ذلك.
     */
    public const MOST_INFLATED = 16 * 1024 * 1024;

    /** وأكبرُ ما يُفكّ من ملفٍّ واحد، بخطوطه وكائناته: ألفُ مجرىً كلٌّ منها تحت الحدّ هو الهجومُ نفسُه */
    public const MOST_IN_ALL = 4 * self::MOST_INFLATED;

    /** قاموسٌ أو قائمةٌ أطولُ من هذا ملفٌّ فاسد، والبحثُ فيه يُعاد لكلِّ صفحة */
    public const MOST_SAID = 512 * 1024;

    /** أكثرُ ما يُمشى من فروعِ الشجرة، وما تشير إليه صفحةٌ واحدةٌ من مجارٍ */
    private const MOST_BRANCHES = 50_000;

    private const CONTENTS_OF_A_PAGE = 1000;

    /** أقلُّ ما يُحسب على فتحِ مجرىً ولو كان خالياً */
    private const AN_OPENING_COSTS = 1000;

    /** أكثرُ ما يضاعف به الضغطُ ما فيه */
    private const DEFLATES_AT_MOST = 1032;

    /** قائمةٌ أو قاموسٌ بكلِّ ما فيه */
    private const WHOLE = '(?<whole><<(?&held)*+>>|\[(?&held)*+\])'
        . '(?(DEFINE)(?<held>[^<>\[\]()]++|<[0-9A-Fa-f\s]*+>|(?&whole)|(?<said>\((?:[^\\\\()]++|\\\\.|(?&said))*+\))))';

    /** @var array<int, string> ما يقوله كلُّ كائن، بلا مجراه */
    private array $says = [];

    /** @var array<int, array{0: int, 1: int}> أين يبدأ مجرى الكائن في الملفّ وكم طولُه */
    private array $streams = [];

    /** حجمُ ما فُكّ حتى الآن، وما كان منه كائنات */
    private int $inflated = 0;

    private int $unpacked = 0;

    public function __construct(private readonly string $raw)
    {
        $at = 0;
        while (preg_match('/(?<![0-9.])(\d{1,10})\s+\d{1,5}\s+obj\b/', $raw, $opened, PREG_OFFSET_CAPTURE, $at) === 1) {
            $number = (int) $opened[1][0];
            $from = $opened[0][1] + strlen($opened[0][0]);

            if (preg_match('/\bendobj\b|>>\s*stream\r?\n/', $raw, $closed, PREG_OFFSET_CAPTURE, $from) !== 1) {
                $this->says[$number] = substr($raw, $from);
                break;
            }
            $end = $closed[0][1];
            $at = $end + strlen($closed[0][0]);
            unset($this->streams[$number]);

            if (! str_starts_with($closed[0][0], '>>')) {
                $this->says[$number] = substr($raw, $from, $end - $from);
                continue;
            }
            $this->says[$number] = substr($raw, $from, $end + 2 - $from);
            $length = $this->lengthOfAStream($this->says[$number], $at);
            $this->streams[$number] = [$at, $length];
            $at += $length;

            if (preg_match('/\/Type\s*\/ObjStm\b/', $this->says[$number]) === 1) $this->unpack($number);
        }
    }

    public function says(int $number): ?string
    {
        return $this->says[$number] ?? null;
    }

    /** @return array<int, string> */
    public function all(): array
    {
        return $this->says;
    }

    /** @return list<int> ذواتُ المجاري بترتيبِ الملفّ */
    public function withAStream(): array
    {
        return array_keys($this->streams);
    }

    /** ما تحت مفتاح: المرجعُ يُتبَع، والقائمةُ والقاموسُ كما كُتبا */
    public function under(string $dictionary, string $key): ?string
    {
        if (strlen($dictionary) > self::MOST_SAID || preg_match('/\/' . $key . '(?![\w.+-])\s*(?:(?<number>\d+)\s+\d+\s+R\b|' . self::WHOLE . ')/s', $dictionary, $found) !== 1) return null;

        return $found['number'] !== '' ? $this->says((int) $found['number']) : $found['whole'];
    }

    /** @return array<string, int|string> ما في قاموسٍ باسمه: رقمُ كائنٍ، أو ما كُتب في مكانه */
    public static function named(string $dictionary): array
    {
        if (strlen($dictionary) > self::MOST_SAID) return [];
        preg_match_all('/\/([^\s()<>\[\]{}\/%]++)\s*(?:(?<number>\d+)\s+\d+\s+R\b|' . self::WHOLE . ')/s', $dictionary, $found, PREG_SET_ORDER);
        $named = [];
        foreach ($found as $one) $named[$one[1]] ??= $one['number'] !== '' ? (int) $one['number'] : $one['whole'];

        return $named;
    }

    /** @return list<int> أرقامُ ما تشير إليه قائمة */
    public static function references(string $list): array
    {
        preg_match_all('/(\d+)\s+\d+\s+R\b/', strlen($list) > self::MOST_SAID ? '' : $list, $found);

        return array_map(intval(...), $found[1]);
    }

    /**
     * الصفحاتُ بترتيبِ قراءتِها لا بترتيبِها في الملفّ: تُمشى الشجرةُ من الفهرس نزولاً.
     *
     * @return array{pages: list<array{contents: list<int>, resources: string}>, more: bool}|null `null`: لا تؤدّي الشجرةُ إلى شيء
     */
    public function pages(int $most): ?array
    {
        $root = null;
        foreach ($this->says as $body) {
            if (preg_match('/\/Type\s*\/Catalog\b/', $body) === 1 && preg_match('/\/Pages\s+(\d+)\s+\d+\s+R\b/', $body, $found) === 1) $root = (int) $found[1];
        }
        if ($root === null) return null;

        $pages = $seen = [];
        // الفروعُ التي نحن داخلَها: ما تحت كلٍّ منها، وأين بلغنا فيه، وما ورّثه
        $open = [[[$root], 0, '']];
        while (count($pages) < $most && ($deep = array_key_last($open)) !== null) {
            [$below, $at, $inherited] = $open[$deep];
            if (! isset($below[$at])) {
                array_pop($open);
                continue;
            }
            $open[$deep][1]++;
            $number = $below[$at];
            $body = $this->says($number);
            // غائبٌ أو شجرةٌ تشير إلى نفسها: لا يوثق بترقيمِ ما بعدها فلا يُعطى
            if ($body === null || isset($seen[$number]) || count($seen) >= self::MOST_BRANCHES) return null;

            $seen[$number] = true;
            $resources = $this->under($body, 'Resources') ?? $inherited;
            $kids = $this->under($body, 'Kids');
            if ($kids !== null) {
                $open[] = [self::references($kids), 0, $resources];
                continue;
            }
            $pages[] = ['contents' => array_slice($this->contentsOf($body), 0, self::CONTENTS_OF_A_PAGE), 'resources' => $resources];
        }

        return $pages === [] ? null : ['pages' => $pages, 'more' => array_filter($open, static fn (array $one): bool => isset($one[0][$one[1]])) !== []];
    }

    /** ما في المجرى إن كان مرشّحُه مفهوماً هنا. ومرشّحُ الصورةِ يُترك: صفحةٌ ممسوحةٌ يُقال إنّها لم تُقرأ */
    public function stream(int $number): ?string
    {
        if (! isset($this->streams[$number]) || $this->inflated > self::MOST_IN_ALL || strlen($this->says[$number]) > self::MOST_SAID) return null;
        $stream = substr($this->raw, ...$this->streams[$number]);
        $this->inflated += self::AN_OPENING_COSTS + strlen($this->says[$number]);
        if (preg_match('/\/Filter\s*(\/\w+|\[[\s\/\w]*+\])/', $this->says[$number], $found) === 1) {
            preg_match_all('/\w+/', $found[1], $filters);
            foreach (count($filters[0]) > 3 ? [''] : $filters[0] as $filter) {
                $packed = strlen($stream);
                $stream = match ($filter) {
                    'FlateDecode' => self::inflated($stream),
                    'ASCII85Decode' => self::fromLetters($stream),
                    default => null,
                };
                if ($stream === null) {
                    // قد يكون فُكّ منه ما يبلغ الحدَّ قبل أن يُردّ، فيُحسب عليه
                    $this->inflated += min($packed * self::DEFLATES_AT_MOST, self::MOST_INFLATED);

                    return null;
                }
            }
        }
        $this->inflated += strlen($stream);

        return $stream;
    }

    private static function inflated(string $stream): ?string
    {
        $inflated = @gzuncompress($stream, self::MOST_INFLATED);
        // برامجُ تُسقط رأسَ zlib، وأخرى تترك قبله بايتاً
        if ($inflated === false) $inflated = @gzinflate($stream, self::MOST_INFLATED) ?: @gzinflate(substr($stream, 1), self::MOST_INFLATED);

        return $inflated === false ? null : $inflated;
    }

    /** بايتاتٌ كُتبت حروفاً، خمسةٌ لكلِّ أربعة، و`z` أربعةُ أصفار */
    private static function fromLetters(string $stream): ?string
    {
        $letters = (string) preg_replace('/\s+/', '', explode('~>', $stream, 2)[0]);
        if (strlen($letters) + 4 * substr_count($letters, 'z') > self::MOST_INFLATED) return null;
        $letters = str_replace('z', '!!!!!', $letters);
        $bytes = '';
        for ($at = 0, $length = strlen($letters); $at < $length; $at += 5) {
            $sum = 0;
            for ($one = 0; $one < 5; $one++) $sum = $sum * 85 + ord($letters[$at + $one] ?? 'u') - 33;
            $bytes .= substr(pack('N', $sum & 0xFFFFFFFF), 0, min(5, $length - $at) - 1);
        }

        return $bytes;
    }

    /** @return list<int> */
    private function contentsOf(string $page): array
    {
        if (preg_match('/\/Contents\s*(?:(\d+)\s+\d+\s+R\b|\[([^\[\]]*+)\])/', $page, $found) !== 1) return [];
        if ($found[1] === '') return self::references($found[2] ?? '');
        $number = (int) $found[1];

        // قد تشير إلى قائمةِ مجارٍ لا إلى مجرىً واحد
        return isset($this->streams[$number]) ? [$number] : self::references((string) $this->says($number));
    }

    /** يُصدَّق ما يقوله عن طولِه إن كان ينتهي هناك فعلاً */
    private function lengthOfAStream(string $dictionary, int $at): int
    {
        if (preg_match('/\/Length\s+(\d++)(?!\s+\d+\s+R\b)/', $dictionary, $found) === 1
            && preg_match('/\G\s*endstream/', $this->raw, $ends, 0, min($at + (int) $found[1], strlen($this->raw))) === 1) return (int) $found[1];
        $end = strpos($this->raw, 'endstream', $at);

        return ($end === false ? strlen($this->raw) : $end) - $at;
    }

    private function unpack(int $number): void
    {
        if ($this->unpacked > self::MOST_INFLATED) return;
        $held = $this->stream($number);
        if ($held === null || preg_match('/\/First\s+(\d+)/', $this->says[$number], $first) !== 1 || (int) $first[1] > self::MOST_SAID) return;

        $places = preg_split('/\s+/', trim(substr($held, 0, (int) $first[1]))) ?: [];
        $body = substr($held, (int) $first[1]);
        // كلُّ كائنٍ بعد الذي قبله: فهرسٌ يعطي المكانَ نفسَه لألفِ كائنٍ يُوقَف عند طولِ ما فيه
        $left = strlen($body);
        for ($i = 0; $i + 1 < count($places) && $left >= 0; $i += 2) {
            $from = (int) $places[$i + 1];
            $this->says[(int) $places[$i]] = $says = substr($body, $from, max(0, (int) ($places[$i + 3] ?? strlen($body)) - $from));
            unset($this->streams[(int) $places[$i]]);
            $left -= strlen($says);
        }
        $this->unpacked += strlen($body);
    }
}
