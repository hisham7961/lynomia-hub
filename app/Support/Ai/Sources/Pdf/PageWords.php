<?php

namespace App\Support\Ai\Sources\Pdf;

use RuntimeException;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Attachments/Readers/Pdf/PageWords.php
 *
 * ما كُتب في صفحةٍ سطراً سطراً بترتيبِ رسمه. كلُّ حرفٍ يوضع حيث وضعته الصفحة: بهذا وحدَه يُعرف السطرُ العربيُّ (يُرسم من
 * اليسار كغيره)، والكلمةُ التي رُسمت قطعاً. ويمتدّ السطرُ ما دام المرسومُ بجانبه، فيبقى عمودا عقدٍ بلغتين منفصلين.
 *
 * ولا يُنظر إلا إلى ما يضع حروفاً: لا يُشغَّل فعلٌ ولا نصٌّ برمجيّ، ولا يُفتح رابطٌ ولا ملفٌّ مضمَّن.
 */
final class PageWords
{
    /** كم يبعد ما بجانب السطر ويبقى منه، لحرفٍ ارتفاعُه واحد */
    private const BESIDE = 1.8;

    /** وكم يعلو أو يهبط، كالأسِّ والحركة */
    private const RAISED = 0.5;

    /** نموذجٌ داخلَ نموذج. وأكثرُ من هذا ملفٌّ يحوي نفسَه */
    private const FORMS_IN_FORMS = 6;

    /**
     * أكثرُ ما يُنظر فيه من ملفٍّ واحد، بعددِ المجاري الكاملة. ويُحسب فوق الطولِ على كلِّ نموذجٍ وخطٍّ ورسمةٍ وحرف: نموذجٌ يرسم نفسَه
     * عشرين مرّةً لا ينتهي، وسطرٌ من ميغابايت يُضغط إلى ألفِ بايت.
     */
    private const STREAMS_AT_MOST = 4;

    private const A_FORM_COSTS = 10_000;

    private const A_PIECE_COSTS = 100;

    private const A_LETTER_COSTS = 32;

    /** حروفُ صفحةٍ واحدة، وطولُ ما يُرسم بأمرٍ واحد، وما يُحفظ من حالاتٍ فوق بعضها، ورموزُ خطوطِ الملفِّ كلِّها. وما فوقها ليس مستنداً */
    private const LETTERS_ON_A_PAGE = 100_000;

    private const LONGEST_PIECE = 128 * 1024;

    private const DEEPEST = 1000;

    private const CODES_IN_ALL = 1_000_000;

    private const NUMBER = '[+-]?(?:\d++\.?\d*+|\.\d++)';

    /** ما يُنظر إليه، كلُّ نوعٍ باسمه، وما عداه يُترك */
    private const PIECES = '~(?(DEFINE)(?<said>\((?:[^\\\\()]++|\\\\.|(?&said))*+\))'
        . '(?<held>[^<>()]++|<[0-9A-Fa-f\s]*+>|(?&said)|<<(?&held)*+>>))'
        // قوسٌ بعد شرطةٍ مائلةٍ من نصٍّ لم يُغلق، لا أوّلُ نصّ
        . '(?|((?<!\\\\)(?&said)|<[0-9A-Fa-f\s]*+>)\s*(Tj|\'|")(*:shown)'
        . '|\[((?:[^\[\]()]++|(?&said))*+)\]\s*TJ(*:spread)'
        . '|(?<![\w.+-])((?:' . self::NUMBER . '\s+){6})(Tm|cm)\b(*:placed)'
        . '|(?<![\w.+-])((?:' . self::NUMBER . '\s+){2})T([dD])\b(*:moved)'
        . '|T(\*)(*:next)'
        . '|/([^\s()<>\[\]{}/%]++)\s+(' . self::NUMBER . ')\s+Tf\b(*:font)'
        . '|(?<![\w.+-])(' . self::NUMBER . ')\s+T([cwzLs])\b(*:set)'
        . '|/[^\s()<>\[\]{}/%]*+\s*<<((?&held)*+)>>\s*BDC\b(*:marked)'
        . '|(?<![^\s\])>])(BT|BMC|BDC|EMC|q|Q)(?![^\s\[(</%])(*:word)'
        . '|/([^\s()<>\[\]{}/%]++)\s+Do\b(*:form)'
        . '|(?<!\S)BI\s(?:.*?)\sID\s.*?\sEI(?!\S)(*:picture)'
        . '|(?<!\\\\)(?&said)(*:aside)'
        . ')~s';

    private int $left = self::STREAMS_AT_MOST * PdfObjects::MOST_INFLATED;

    /** @var list<PageLine> */
    private array $lines = [];

    private bool $missed = false;

    /** @var array<string, PdfFont> بالكائن الذي يصفه */
    private array $fonts = [];

    private int $codes = 0;

    private int $letters = 0;

    /** @var array<int, ?string> ما يقوله كلُّ نموذجٍ برقمه، و`null` لما ليس نموذجاً */
    private array $forms = [];

    /** @var list<array{says: string, from: float, to: float, at: ?array{float, float, float, float}}|null> ما يقوم مقامَ حروفٍ مرسومة، لكلِّ جزءٍ معلَّم */
    private array $instead = [];

    /** @var list<int> مواضعُ ما يقول منها كلاماً */
    private array $meant = [];

    /** @var array{turned: list<float>, font: PdfFont, size: float, apart: float, words: float, wide: float, down: float, raised: float} */
    private array $state;

    /** @var list<array{turned: list<float>, font: PdfFont, size: float, apart: float, words: float, wide: float, down: float, raised: float}> */
    private array $kept = [];

    /** @var list<float> */
    private array $pen = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @var list<float> أين بدأ السطرُ الذي يُكتب */
    private array $margin = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0];

    /** @param  array<string, string>  $elsewhere  خطوطُ الملفِّ بأسمائها، لصفحةٍ لا تقول أيَّها تعني */
    public function __construct(private readonly PdfObjects $file, private readonly array $elsewhere = [])
    {
        $this->state = self::atFirst();
    }

    /**
     * أسطرُ صفحةٍ واحدة
     *
     * @return list<string>
     */
    public function on(string $content, string $resources): array
    {
        $this->lines = $this->instead = $this->meant = $this->kept = [];
        $this->missed = false;
        $this->letters = 0;
        $this->state = self::atFirst();
        $this->draw($content, $resources, 0);

        return PageLine::read($this->lines);
    }

    /** أفي الصفحةِ الأخيرةِ ما لم يُفتح؟ */
    public function missedSomething(): bool
    {
        return $this->missed;
    }

    /** أبقي في الصفحاتِ أكثرُ ممّا يُنظر فيه؟ */
    public function stoppedShort(): bool
    {
        return $this->left < 0;
    }

    private function draw(string $content, string $resources, int $deep): void
    {
        $fonts = $this->file->under($resources, 'Font') ?? '';
        $forms = $this->file->under($resources, 'XObject') ?? '';
        $this->left -= strlen($content) + strlen($resources) + strlen($fonts) + strlen($forms) + ($deep > 0 ? self::A_FORM_COSTS : 0);
        if ($this->stoppedShort()) return;
        [$fonts, $forms] = [PdfObjects::named($fonts), PdfObjects::named($forms)];

        preg_replace_callback(self::PIECES, function (array $piece) use ($fonts, $forms, $resources, $deep): string {
            $this->left -= self::A_PIECE_COSTS;
            if ($this->stoppedShort()) return '';
            if (strlen($piece[0]) > self::LONGEST_PIECE) {
                $this->missed = $this->missed || $piece['MARK'] !== 'picture';

                return '';
            }
            match ($piece['MARK']) {
                'shown' => $this->shown($piece[3], $piece[4]),
                'spread' => $this->show(self::parts($piece[3])),
                'placed' => $this->placed(self::numbers($piece[3]), $piece[4] === 'cm'),
                'moved' => $this->moved(self::numbers($piece[3]), $piece[4] === 'D'),
                'next' => $this->next(),
                'font' => $this->use($this->font($fonts, $piece[3]), (float) $piece[4]),
                'set' => $this->set($piece[4], (float) $piece[3]),
                'marked' => $this->mark($piece[3]),
                'word' => $this->word($piece[3]),
                'form' => $this->form($forms, $piece[3], $resources, $deep),
                default => null,
            };

            return '';
        }, $content) ?? throw new RuntimeException('تعذّر تفكيكُ صفحة');
    }

    private function word(string $word): void
    {
        match ($word) {
            'q' => $this->kept[] = count($this->kept) < self::DEEPEST ? $this->state : throw new RuntimeException('حالاتٌ محفوظةٌ بلا نهاية'),
            'Q' => $this->state = array_pop($this->kept) ?? $this->state,
            'EMC' => $this->unmark(),
            'BMC', 'BDC' => $this->instead(null),
            default => $this->pen = $this->margin = [1.0, 0.0, 0.0, 1.0, 0.0, 0.0],
        };
    }

    private function set(string $which, float $to): void
    {
        match ($which) {
            'c' => $this->state['apart'] = $to,
            'w' => $this->state['words'] = $to,
            'z' => $this->state['wide'] = $to / 100,
            'L' => $this->state['down'] = $to,
            default => $this->state['raised'] = $to,
        };
    }

    private function use(PdfFont $font, float $size): void
    {
        $this->state['font'] = $font;
        $this->state['size'] = $size;
    }

    /** @param  list<float>  $to */
    private function placed(array $to, bool $page): void
    {
        if ($page) {
            $this->state['turned'] = self::times($to, $this->state['turned']);
        } else {
            $this->pen = $this->margin = $to;
        }
    }

    /** @param  list<float>  $by */
    private function moved(array $by, bool $apart): void
    {
        if ($apart) $this->state['down'] = -$by[1];
        $this->pen = $this->margin = self::times([1.0, 0.0, 0.0, 1.0, $by[0], $by[1]], $this->margin);
    }

    private function next(): void
    {
        $this->moved([0.0, -$this->state['down']], false);
    }

    private function shown(string $words, string $how): void
    {
        if ($how !== 'Tj') $this->next();
        $this->show(self::parts($words));
    }

    /** @param  list<string|float>  $parts  رموزٌ، وكم يُرجَع بينها بالألف */
    private function show(array $parts): void
    {
        ['font' => $font, 'size' => $size, 'apart' => $apart, 'words' => $words, 'wide' => $wide, 'raised' => $raised] = $this->state;
        $at = self::times($this->pen, $this->state['turned']);
        $long = hypot($at[0], $at[1]);
        $height = abs($size) * hypot($at[2], $at[3]);
        $gone = 0.0;
        $letters = [];
        [$least, $most] = [INF, -INF];
        // على امتدادِ السطرِ وعبره، كيفما وقع في الصفحة
        [$x, $y] = $long > 0.0 ? [$at[0] / $long, $at[1] / $long] : [1.0, 0.0];
        [$left, $base] = [$at[4] + $raised * $at[2], $at[5] + $raised * $at[3]];
        $start = $left * $x + $base * $y;

        $count = array_sum(array_map(static fn (string|float $part): int => is_string($part) ? strlen($part) : 0, $parts));
        $this->letters += $count;
        $this->left = $this->letters > self::LETTERS_ON_A_PAGE ? -1 : $this->left - $count * self::A_LETTER_COSTS;
        if ($this->stoppedShort()) return;

        foreach ($parts as $part) {
            if (is_float($part)) {
                $gone -= $part / 1000 * $size * $wide;
                continue;
            }
            foreach ($font->read($part) as [$says, $width, $isASpace]) {
                $ends = $gone + ($width * $size + $apart) * $wide;
                $from = $start + min($gone, $ends) * $long;
                $to = $start + max($gone, $ends) * $long;
                [$least, $most] = [min($least, $from), max($most, $to)];
                $gone = $ends + ($isASpace ? $words * $wide : 0.0);
                // وما يقوله الرمزُ يُحسب على الصفحة كما يُحسب الرمز
                $this->letters += max(0, strlen($says) - 4);
                $letters[] = [$from, $to, $says];
            }
        }
        $this->pen = self::times([1.0, 0.0, 0.0, 1.0, $gone, 0.0], $this->pen);
        if ($height <= 0.0 || $most < $least) return;

        $this->put($letters, $least, $most, [$x, $y, $base * $x - $left * $y, $height]);
    }

    /**
     * @param  list<array{0: float, 1: float, 2: string}>  $letters
     * @param  array{float, float, float, float}  $at  اتّجاهُ السطرِ، وبُعدُه عبر الصفحة، وارتفاعُ حروفه
     */
    private function put(array $letters, float $from, float $to, array $at): void
    {
        $one = $this->meant === [] ? null : $this->meant[count($this->meant) - 1];
        $meant = $one === null ? null : $this->instead[$one];
        if ($meant !== null) {
            // الملفُّ يقول ما تعنيه هذه الرسومُ كلُّها معاً
            $meant['at'] ??= $at;
            if (abs($meant['at'][2] - $at[2]) <= $at[3]) {
                $meant['from'] = min($meant['from'], $from);
                $meant['to'] = max($meant['to'], $to);
            }
            $this->instead[$one] = $meant;

            return;
        }
        if ($letters === []) return;

        $line = $this->lines[count($this->lines) - 1] ?? null;
        if ($line === null || ! $line->goesOnWith($from, $to, $at, self::BESIDE, self::RAISED)) $line = $this->lines[] = new PageLine($at);
        $line->take($letters, $from, $to, $at[3]);

        // قد يُرسم بعضُ السطرِ من طرفه البعيد، ثمّ يبلغ بقيّتَه
        $before = $this->lines[count($this->lines) - 2] ?? null;
        if ($before !== null && $before->isMetBy($line, self::BESIDE, self::RAISED)) array_pop($this->lines);
    }

    private function mark(string $with): void
    {
        $says = preg_match('~/ActualText\s*(\((?:[^\\\\()]++|\\\\.)*+\)|<[0-9A-Fa-f\s]*+>)~s', $with, $found) === 1 ? self::said((string) (self::parts($found[1])[0] ?? '')) : null;
        $this->instead($says);
    }

    private function instead(?string $says): void
    {
        if (count($this->instead) >= self::DEEPEST) throw new RuntimeException('أجزاءٌ معلَّمةٌ بلا نهاية');
        if ($says !== null) $this->meant[] = count($this->instead);
        $this->instead[] = $says === null ? null : ['says' => $says, 'from' => INF, 'to' => -INF, 'at' => null];
    }

    private function unmark(): void
    {
        $meant = array_pop($this->instead);
        if ($meant !== null) array_pop($this->meant);
        if ($meant !== null && $meant['at'] !== null && $meant['says'] !== '') {
            $this->put([[$meant['from'], $meant['to'], PdfFont::ordinary($meant['says'])]], $meant['from'], $meant['to'], $meant['at']);
        }
    }

    /** @param  array<string, int|string>  $forms */
    private function form(array $forms, string $name, string $resources, int $deep): void
    {
        $number = $forms[$name] ?? null;
        if (! is_int($number)) return;
        if (! array_key_exists($number, $this->forms)) {
            $says = (string) $this->file->says($number);
            $this->forms[$number] = preg_match('/\/Subtype\s*\/Form\b/', $says) === 1 ? $says : null;
        }
        $says = $this->forms[$number];
        if ($says === null) return;

        $content = $deep >= self::FORMS_IN_FORMS ? null : $this->file->stream($number);
        if ($content === null) {
            $this->missed = true;

            return;
        }

        $before = [$this->state, $this->kept, $this->pen, $this->margin];
        if (preg_match('/\/Matrix\s*\[([^\[\]]*+)\]/', $says, $found) === 1 && count($turned = self::numbers($found[1])) === 6) {
            $this->state['turned'] = self::times($turned, $this->state['turned']);
        }
        $this->draw($content, $this->file->under($says, 'Resources') ?? $resources, $deep + 1);
        [$this->state, $this->kept, $this->pen, $this->margin] = $before;
    }

    /** @param  array<string, int|string>  $fonts */
    private function font(array $fonts, string $name): PdfFont
    {
        $says = $fonts[$name] ?? $this->elsewhere[$name] ?? null;
        if (is_int($says)) $says = $this->file->says($says);
        if ($says === null) return PdfFont::plain();
        if (isset($this->fonts[$says])) return $this->fonts[$says];
        $this->fonts[$says] = $font = PdfFont::of($this->file, $says);
        $this->codes += $font->codes();
        $this->left = $this->codes > self::CODES_IN_ALL ? -1 : $this->left - self::A_FORM_COSTS;

        return $font;
    }

    /** @return array{turned: list<float>, font: PdfFont, size: float, apart: float, words: float, wide: float, down: float, raised: float} */
    private static function atFirst(): array
    {
        return ['turned' => [1.0, 0.0, 0.0, 1.0, 0.0, 0.0], 'font' => PdfFont::plain(), 'size' => 1.0, 'apart' => 0.0, 'words' => 0.0, 'wide' => 1.0, 'down' => 0.0, 'raised' => 0.0];
    }

    /**
     * الرموزُ كما هي والأرقامُ بينها
     *
     * @return list<string|float>
     */
    private static function parts(string $list): array
    {
        preg_match_all('~(?<said>\((?:[^\\\\()]++|\\\\.|(?&said))*+\))|<([0-9A-Fa-f\s]*+)>|' . self::NUMBER . '~s', $list, $found, PREG_SET_ORDER);

        return array_map(static function (array $one): string|float {
            if (isset($one[2])) {
                $hex = (string) preg_replace('/\s+/', '', $one[2]);

                return (string) hex2bin(strlen($hex) % 2 === 0 ? $hex : $hex . '0');
            }

            return isset($one[1]) ? self::unescaped(substr($one[1], 1, -1)) : (float) $one[0];
        }, $found);
    }

    private static function unescaped(string $said): string
    {
        return ! str_contains($said, '\\') ? $said : (string) preg_replace_callback('/\\\\(?:([0-7]{1,3})|(\r\n|\r|\n)|(.))/s', static fn (array $one): string => match (true) {
            isset($one[3]) => ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f"][$one[3]] ?? $one[3],
            // انتهى سطرُ الملفِّ لا الكلام
            isset($one[2]) => '',
            default => chr((int) octdec($one[1]) & 0xFF),
        }, $said);
    }

    /** كلامٌ أعطاه الملفُّ كلاماً لا رموزَ خطّ */
    private static function said(string $bytes): string
    {
        return match (true) {
            str_starts_with($bytes, "\xFE\xFF") => (string) mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE'),
            str_starts_with($bytes, "\xEF\xBB\xBF") => mb_scrub(substr($bytes, 3), 'UTF-8'),
            default => (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252'),
        };
    }

    /** @return list<float> */
    private static function numbers(string $list): array
    {
        return array_map(floatval(...), preg_split('/\s+/', trim($list)) ?: []);
    }

    /**
     * نقلةٌ بعد أخرى
     *
     * @param  list<float>  $one
     * @param  list<float>  $then
     * @return list<float>
     */
    private static function times(array $one, array $then): array
    {
        return [
            $one[0] * $then[0] + $one[1] * $then[2],
            $one[0] * $then[1] + $one[1] * $then[3],
            $one[2] * $then[0] + $one[3] * $then[2],
            $one[2] * $then[1] + $one[3] * $then[3],
            $one[4] * $then[0] + $one[5] * $then[2] + $then[4],
            $one[4] * $then[1] + $one[5] * $then[3] + $then[5],
        ];
    }
}
