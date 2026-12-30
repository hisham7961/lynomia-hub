<?php

namespace App\Support\Ai\Privacy;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Ai/Privacy/Minimiser.php
 *
 * رمزٌ يقوم مقام الاسم حين يخرج الطلب، ويعود الاسمُ في الجواب من خريطةٍ لا تغادر العملية. والرمزُ `[[C1]]` لا يشبه
 * كلاماً، فإعادتُه مطابقةٌ لا تخمين، وما اخترعه النموذجُ منها يُرى.
 *
 * وثلاثةُ فروقٍ عن الأصل: تُسأل القاعدةُ عن الأسماء (`NameBook`) فلا يلزم أن تعلنها أداة؛ والهاتفُ والبريدُ رمزٌ
 * يعود لا محذوف؛ واسمان متطابقان رمزان (الأصلُ مفتاحُه الاسمُ، فيصير العميلان واحداً).
 */
final class Minimiser
{
    public const OFF = 'off';

    public const NUMBERS = 'numbers';

    public const NAMES = 'names';

    public const LEVELS = [
        self::OFF => 'لا يُخفى شيء',
        self::NUMBERS => 'الأرقام الشخصية وحدها',
        self::NAMES => 'الأرقام الشخصية والأسماء',
    ];

    public const HIDES = [
        self::OFF => 'يخرج ما يراه السائل كما هو',
        self::NUMBERS => 'الهاتف والبريد والهوية والجواز والآيبان',
        self::NAMES => 'ومعها أسماء العملاء والموردين والموظفين المسجلين في Hub',
    ];

    /** ما يُكتب مكان رمزٍ لم نعطه */
    public const INVENTED = '[اسم اختلقه النموذج]';

    private const MEANS = ['C' => 'عميل', 'S' => 'مورّد', 'U' => 'شخص', 'N' => 'جهة', 'T' => 'هاتف أو بريد أو رقم شخصي'];

    private const TOKEN = '/\[\[\s*([A-Z]\d+)\s*\]\]/u';

    /** مفاتيحُ في الطلب قيمتُها اسمُ دورٍ أو أداةٍ أو معرّفُ نداء، لا كلام */
    public const NOT_TEXT = ['role', 'type', 'id', 'tool_call_id', 'name', 'finish_reason'];

    /** حقولٌ قيمتُها رقمُ شخصٍ أياً كان شكلُها، وفيها ما يُكتب فيه الاسمُ مع الهاتف */
    private const PERSONAL = 'phone|recPhone|supPhone|supportPhone|mobile|number|msisdn|iccid|imsi|email|supEmail|recovery|iban|iqama|passport|civilId|emergency|card|accountNo';

    /** نصٌّ حرٌّ فيه أسماءُ أشخاصٍ لا سجلَّ لهم */
    private const NAMED = 'partners';

    private ?NameBook $book;

    /** @var array<string, string> ما يقوم الرمزُ مقامه => الرمز */
    private array $tokens = [];

    /** @var array<string, string> الرمزُ => ما يُكتب مكانه في الجواب */
    private array $shown = [];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, true> رموزُ هذا الطلب، ومنها يُكتب شرحُها */
    private array $sent = [];

    /** @var array<string, array{0: string, 1: list<string>}> نصٌّ مرّ من قبل: المحادثةُ تُعاد كاملةً في كلِّ خطوة */
    private array $done = [];

    private function __construct(string $level)
    {
        $this->book = $level === self::NAMES ? new NameBook : null;
    }

    /** قيمةٌ لا نعرفها تُعامَل بالأشدّ */
    public static function level(): string
    {
        $level = (string) (setting('ai.hide_names', 'off') ?: self::OFF);

        return isset(self::LEVELS[$level]) ? $level : self::NAMES;
    }

    /** لطلبٍ واحد. و`null`: لا يُخفى شيء، فلا يُمسّ حرف */
    public static function forRequest(): ?self
    {
        $level = self::level();

        return $level === self::OFF ? null : new self($level);
    }

    /** الأرقامُ الشخصيةُ وحدَها، مهما كان الإعداد: لجولةٍ لا يحمل مزوّدٌ لها «مقيداً» */
    public static function ofNumbers(): self
    {
        return new self(self::NUMBERS);
    }

    /** المحادثةُ كما تخرج: كلُّ دورٍ ونتيجةِ أداةٍ ومرفق @param array<string, mixed> $payload @return array<string, mixed> */
    public function leaving(array $payload): array
    {
        $this->sent = [];
        $messages = (array) $this->each($payload['messages'] ?? [], fn (string $s) => $this->hide($s));
        if ($this->sent !== []) {
            $at = array_search('system', array_column($messages, 'role'), true);
            if ($at !== false && is_string($messages[$at]['content'] ?? null)) $messages[$at]['content'] .= "\n\n" . $this->explained();
            else array_unshift($messages, ['role' => 'system', 'content' => $this->explained()]);
        }

        return ['messages' => $messages] + $payload;
    }

    /** ردُّ البوّابة وقد عادت أسماؤه، في الجواب وفي وسائط الأدوات @param array<string, mixed> $data @return array<string, mixed> */
    public function returning(array $data): array
    {
        if (is_array($data['choices'] ?? null)) $data['choices'] = $this->each($data['choices'], fn (string $s, string $key) => $this->restore($s, $key === 'arguments' || self::isJson($s)));

        return $data;
    }

    /** نصٌّ يُفهرَس بالمعنى: الرمزُ يتغيّر من طلبٍ إلى طلب فلا يُبحث به، فتُكتب مكانه صفتُه ولا يعود @param list<string> $texts @return list<string> */
    public function blanked(array $texts): array
    {
        return array_map(fn (string $s) => (string) preg_replace_callback(self::TOKEN, fn (array $m) => self::MEANS[$m[1][0]] ?? 'اسم', $this->hide($s)), $texts);
    }

    private function hide(string $text): string
    {
        $key = md5($text);
        if (! isset($this->done[$key])) {
            $before = $this->sent;
            $this->sent = [];
            $out = $this->swap($text);
            $this->done[$key] = [$out, array_map('strval', array_keys($this->sent))];
            $this->sent += $before;
        }
        foreach ($this->done[$key][1] as $token) $this->sent[$token] = true;

        return $this->done[$key][0];
    }

    private function swap(string $text): string
    {
        $text = self::plain($text);
        // ما يشبه رموزَنا في نصٍّ مكتوبٍ ليس منها، فلا يعود اسماً لأحد
        $text = (string) preg_replace(self::TOKEN, '[$1]', $text);

        $keys = self::PERSONAL . ($this->book === null ? '' : '|' . self::NAMED);
        $text = (string) preg_replace_callback('/"(?:' . $keys . ')"\s*:\s*"\K(?:[^"\\\\]|\\\\.)+(?=")/i', fn (array $m) => $this->token('T', $m[0], (string) (json_decode('"' . $m[0] . '"') ?? $m[0])), $text);
        $text = self::put($text, array_map(fn (array $c) => [$c[1], strlen($c[0]), $this->token('T', $c[0], $c[0])], Sensitivity::personal($text)));
        if ($this->book === null) return $text;

        // سطرٌ جديدٌ في JSON حرفان، فلا يلتصق ثانيهما بالكلمة بعده. الطولُ نفسُه فالمواضعُ هي هي
        $read = (string) preg_replace('/\\\\\\\\(*SKIP)(*F)|\\\\[nrtbf]/', "\n ", $text);
        $names = [];
        foreach ($this->book->in($read) as $n) {
            $token = $this->named($n['form'], $read, $n['from'], $n['to']);
            if ($token !== null) $names[] = [$n['from'], $n['to'] - $n['from'], $token];
        }

        return self::put($text, $names);
    }

    /** حرفٌ عربيٌّ مكتوبٌ `\u0627` داخل JSON يُقرأ حرفاً، والمعنى واحد */
    public static function plain(string $text): string
    {
        return (string) preg_replace_callback('/\\\\\\\\(*SKIP)(*F)|(?:\\\\u(?!00[0-7])[0-9a-f]{4})+/i', fn (array $m) => json_decode('"' . $m[0] . '"') ?? $m[0], mb_scrub($text, 'UTF-8'));
    }

    /** رمزُ هذا الاسم. وإن حمله سجلّان فلكلٍّ رمزُه حين يقول صفُّه أيُّهما هو */
    private function named(string $form, string $text, int $from, int $to): ?string
    {
        $f = $this->book->form($form);
        // في الجدول نفسِه: الموظفُ وحسابُه باسمٍ واحد شخصٌ واحد
        if ($f['common'] || max([0, ...array_map('count', $f['ids'])]) > 1) {
            // صفُّه ما بقي مفتوحاً حوله؛ وصفٌّ أُغلق قبله ليس له
            $open = strrpos(substr($text, 0, $from), '{');
            $row = $open === false || strpos(substr($text, $open, $from - $open), '}') !== false ? '' : substr($text, $open, (strpos($text, '}', $to) ?: strlen($text)) - $open);
            preg_match_all('/"\w*id"\s*:\s*"?([\w\-]+)"?\s*(?:,|$)/i', $row, $m);
            // مفاتيحُ المصفوفة أعدادٌ إن كانت أرقاماً، فتُقابَل نصّاً
            $here = [];
            foreach ($f['ids'] as $known) foreach ($known as $id => $as) if (in_array((string) $id, $m[1], true)) $here[(string) $id] = $as;
            if (count($here) === 1) return $this->token($f['kind'], $form . '#' . array_key_first($here), (string) reset($here));
            if ($f['common']) return null;
        }

        return $this->token($f['kind'], $form, $f['show']);
    }

    private function token(string $letter, string $for, string $show): string
    {
        $key = $letter . ':' . $for;
        if (! isset($this->tokens[$key])) {
            $this->tokens[$key] = '[[' . $letter . ($this->counts[$letter] = ($this->counts[$letter] ?? 0) + 1) . ']]';
            $this->shown[$this->tokens[$key]] = $show;
        }
        $this->sent[$this->tokens[$key]] = true;

        return $this->tokens[$key];
    }

    /** سطرٌ للنموذج: ما الرمز، وأيُّ رمزين قد يكونان واحداً */
    private function explained(): string
    {
        $letters = array_intersect_key(self::MEANS, array_flip(array_map(fn (string $t) => $t[2], array_map('strval', array_keys($this->sent)))));
        $said = 'رموزٌ مثل ' . array_key_first($this->sent) . ' تقوم مقام ما أخفاه Hub: ' . implode('، ', array_map(fn (string $l, string $m) => $l . ' ' . $m, array_keys($letters), $letters))
            . '. اكتب الرمزَ كما هو حيث تكتب الاسم، وفي وسائط الأدوات أيضاً. لا تخمّن صاحبَه، ولا تكتب رمزاً لم يَرِد.';

        foreach ($this->tokens as $key => $token) {
            if (! isset($this->sent[$token]) || $this->book === null || $key[0] === 'T' || str_contains($key, '#')) continue;
            $form = substr($key, 2);
            $may = [];
            foreach (array_merge([$form], array_keys($this->book->form($form)['of'])) as $full) {
                foreach ($this->tokens as $other => $t) if ($t !== $token && isset($this->sent[$t]) && ($o = substr($other, 2)) !== '' && ($o === $full || str_starts_with($o, $full . '#'))) $may[$t] = true;
            }
            if ($may !== []) $said .= ' و' . $token . ' قد يكون ' . implode(' أو ', array_keys($may)) . '.';
        }

        return $said;
    }

    private function restore(string $text, bool $json): string
    {
        return (string) preg_replace_callback('/(ل)?(ـ?)' . substr(self::TOKEN, 1, -2) . '/u', function (array $m) use ($json): string {
            $name = $this->shown['[[' . $m[3] . ']]'] ?? self::INVENTED;
            // «ل» و«النور» تُكتبان «للنور»
            if ($m[1] !== '' && str_starts_with($name, 'ال')) [$m[1], $m[2], $name] = ['لل', '', mb_substr($name, 2)];

            return $m[1] . $m[2] . ($json ? substr((string) json_encode($name, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1) : $name);
        }, $text);
    }

    /** جوابٌ مهيكلٌ يُفكّ بعدنا، فعلامةُ اقتباسٍ في اسمٍ لا تكسره */
    private static function isJson(string $text): bool
    {
        return preg_match('/^\s*(?:```(?:json)?\s*)?(?:\{|\[(?!\[))/u', $text) === 1;
    }

    /** @param list<array{0: int, 1: int, 2: string}> $swaps الموضعُ والطولُ والبديل، بترتيب المواضع */
    private static function put(string $text, array $swaps): string
    {
        foreach (array_reverse($swaps) as [$at, $length, $with]) $text = substr_replace($text, $with, $at, $length);

        return $text;
    }

    /**
     * كلُّ نصٍّ في هذا، إلا أسماءَ الأدوار والأدوات والمعرّفات. والدالّةُ تكتب ما أرسلته في `$sent`
     *
     * @param  \Closure(string, string): string  $do
     *
     * @phpstan-impure
     */
    private function each(mixed $v, \Closure $do, string $key = ''): mixed
    {
        if (is_string($v)) return in_array($key, self::NOT_TEXT, true) || str_starts_with($v, 'data:') ? $v : $do($v, $key);
        if (is_array($v)) foreach ($v as $k => $x) $v[$k] = $this->each($x, $do, (string) $k);

        return $v;
    }
}
