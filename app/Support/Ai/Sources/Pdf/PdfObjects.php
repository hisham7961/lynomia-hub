<?php

namespace App\Support\Ai\Sources\Pdf;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Attachments/Readers/Pdf/PdfObjects.php
 *
 * كائناتُ ملفِّ PDF بأرقامها أينما وضعها الملفّ: البرامجُ الحديثة تضع الصغيرَ منها في مجاري مضغوطة. وما كُتب مرّتين
 * فالأخيرُ هو المعتمد (برنامجٌ حفظ ما تغيّر وحدَه).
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

    /** قائمةٌ أو قاموسٌ بكلِّ ما فيه */
    private const WHOLE = '(?<whole><<(?&held)*+>>|\[(?&held)*+\])'
        . '(?(DEFINE)(?<held>[^<>\[\]()]++|<[0-9A-Fa-f\s]*+>|(?&whole)|(?<said>\((?:[^\\\\()]++|\\\\.|(?&said))*+\))))';

    /** @var array<int, string> ما يقوله كلُّ كائن، بلا مجراه */
    private array $says = [];

    /** @var array<int, array{0: int, 1: int}> أين يبدأ مجرى الكائن في الملفّ وكم طولُه */
    private array $streams = [];

    /** حجمُ ما فُكّ حتى الآن */
    private int $inflated = 0;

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
        if (preg_match('/\/' . $key . '(?![\w.+-])\s*(?:(?<number>\d+)\s+\d+\s+R\b|' . self::WHOLE . ')/s', $dictionary, $found) !== 1) return null;

        return $found['number'] !== '' ? $this->says((int) $found['number']) : $found['whole'];
    }

    /** @return list<int> أرقامُ ما تشير إليه قائمة */
    public static function references(string $list): array
    {
        preg_match_all('/(\d+)\s+\d+\s+R\b/', $list, $found);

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
        $queue = [[$root, '']];
        while ($queue !== [] && count($pages) < $most) {
            [$number, $inherited] = array_shift($queue);
            $body = $this->says($number);
            // غائبٌ أو شجرةٌ تشير إلى نفسها: لا يوثق بترقيمِ ما بعدها فلا يُعطى
            if ($body === null || isset($seen[$number])) return null;

            $seen[$number] = true;
            $resources = $this->under($body, 'Resources') ?? $inherited;
            $below = $this->under($body, 'Kids');
            if ($below !== null) {
                $queue = [...array_map(static fn (int $one): array => [$one, $resources], self::references($below)), ...$queue];
                continue;
            }
            $pages[] = ['contents' => $this->contentsOf($body), 'resources' => $resources];
        }

        return $pages === [] ? null : ['pages' => $pages, 'more' => $queue !== []];
    }

    /** ما في المجرى إن كان مرشّحُه مفهوماً هنا. ومرشّحُ الصورةِ يُترك: صفحةٌ ممسوحةٌ يُقال إنّها لم تُقرأ */
    public function stream(int $number): ?string
    {
        if (! isset($this->streams[$number]) || $this->inflated > self::MOST_IN_ALL) return null;
        $stream = substr($this->raw, ...$this->streams[$number]);
        if (preg_match('/\/Filter\s*(\/\w+|\[[^\]]*\])/', $this->says[$number], $found) === 1) {
            preg_match_all('/\w+/', $found[1], $filters);
            foreach ($filters[0] as $filter) {
                $stream = match ($filter) {
                    'FlateDecode' => self::inflated($stream),
                    'ASCII85Decode' => self::fromLetters($stream),
                    default => null,
                };
                if ($stream === null) return null;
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

    /** بايتاتٌ كُتبت حروفاً، خمسةٌ لكلِّ أربعة */
    private static function fromLetters(string $stream): string
    {
        $letters = str_replace('z', '!!!!!', (string) preg_replace('/\s+/', '', explode('~>', $stream, 2)[0]));
        $bytes = '';
        foreach (str_split($letters, 5) as $five) {
            $sum = 0;
            foreach (str_split(str_pad($five, 5, 'u')) as $letter) $sum = $sum * 85 + ord($letter) - 33;
            $bytes .= substr(pack('N', $sum & 0xFFFFFFFF), 0, strlen($five) - 1);
        }

        return $bytes;
    }

    /** @return list<int> */
    private function contentsOf(string $page): array
    {
        if (preg_match('/\/Contents\s*(?:(\d+)\s+\d+\s+R\b|\[([^\]]*)\])/', $page, $found) !== 1) return [];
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
        $held = $this->stream($number);
        if ($held === null || preg_match('/\/First\s+(\d+)/', $this->says[$number], $first) !== 1) return;

        $places = preg_split('/\s+/', trim(substr($held, 0, (int) $first[1]))) ?: [];
        $body = substr($held, (int) $first[1]);
        for ($i = 0; $i + 1 < count($places); $i += 2) {
            $from = (int) $places[$i + 1];
            $this->says[(int) $places[$i]] = substr($body, $from, max(0, (int) ($places[$i + 3] ?? strlen($body)) - $from));
            unset($this->streams[(int) $places[$i]]);
        }
    }
}
