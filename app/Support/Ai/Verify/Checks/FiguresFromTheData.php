<?php

namespace App\Support\Ai\Verify\Checks;

use App\Support\Ai\Verify\FigureCheck;
use App\Support\Ai\Verify\Text;

/**
 * **رقمٌ في ملخّصٍ محفوظ لا يوجد في بياناته ولا يُحسب منها** (C-045) يُكتب تحته أنّا لم نجده.
 *
 * الملخّصُ يجمع ويقارن، فلا يُسأل عن كلِّ رقمٍ كما يُسأل جوابُ «اسأل Hub» (`HasItsSources`). يُسأل عن المبلغ والنسبة وما بلغ مئة،
 * وبعد أن تُجرَّب عليه حساباتُ القارئ: مجموعُ متجاورَين أو ثلاثة، وفرقُهما، ونسبةُ أحدهما إلى الآخر، ومتوسّطُ القائمة.
 * و«متجاورة» تعني حقائقَ كائنٍ واحد، أو عموداً واحداً من قائمة، أو مبالغَ عملةٍ واحدة، أو السطرَ المكتوبَ نفسَه: فلو قُبل كلُّ رقمين
 * لوُجد لكلِّ نسبةٍ أصل. وعمودُ القياس يُقارَن أوّلُه وآخرُه وأعلاه وأدناه وحدَها. ولا تُحسب نسبةٌ من أرقامٍ في كلامٍ مكتوب، ويُحسب ما قاله: «خصمت 5% من 800».
 * ولا يُجمع مبلغان بعملتين ولا يُنسب أحدُهما إلى الآخر، ولا يُقبل مجموعُ دنانيرَ رقماً بالدولار.
 * والعددُ الصغيرُ بلا وحدةٍ («3 عوائق») قد يكون عدَّ القارئ لما لا تعدّه البيانات، فلا يُسأل عنه ما لم يجاوز أطولَ ما يُعدّ فيها (`most`).
 */
final class FiguresFromTheData
{
    public const NOTE = 'أرقام لم نجدها في البيانات ولا تُحسب منها: ';

    /** ما زاد من الأرقام المتجاورة على هذا يُنتج أيَّ نسبة */
    private const NEAR = 8;

    private const PERCENT = '/^\s*(?:%|٪|بالم[ئاي]*ه|في الم[ئاي]*ه|percent)/u';

    /** رقمٌ يُقترح لا رقمٌ يُروى: «ارفعه إلى 80%»، «خلال 120 يوماً» */
    private const PROPOSED = '/(?:الي|حتي|خلال|بحدود|هدف\p{L}*|لا (?:يقل|يزيد|تقل|تزيد) عن)(?: \p{L}+)? ?$/u';

    /** خانةٌ تعدّ ولا تُسعّر، وإن كان في صفّها عملة */
    private const COUNTED = '/(?:^n$|hours|days|count|qty|quantity|progress|pct|percent|minutes)/i';

    private const THOUSAND = '/^ ?(?:الف|الاف|k)(?!\p{L})/u';

    private const MILLION = '/^ ?(?:مليون|ملايين|m)(?!\p{L})/u';

    /** @var list<array{list<float>, bool, bool, list<string>}> الأرقامُ المتجاورة، أتُجمع؟ أتُنسب؟ وعملتُها إن عُرفت */
    private array $near = [];

    /** @var array<string, list<float>> */
    private array $money = [];

    /** @var list<float> ما قاله كلامٌ ولم يحسبه: «خصمت 5% من 800» = 40 و760 */
    private array $said = [];

    /** أكثرُ ما يُعدّ في البيانات بالعين: أطولُ قائمةٍ، أو أطولُ تعدادٍ في جملة. وعددٌ فوقه لم يُعدّ منها */
    private int $most = 0;

    /** «8.2 ساعة في اليوم»: متوسّطٌ يُقسم فيه رقمٌ من كائنٍ على رقمٍ من غيره */
    private const AVERAGE = '/معدل|متوسط|في (?:اليوم|الاسبوع|الشهر)|يوميا|اسبوعيا|شهريا|لكل|average|per /u';

    /** @var list<float> حقائقُ الكائنات كلِّها */
    private array $facts = [];

    /** @param array<array-key, mixed> $payload ما أُرسل للنموذج */
    private function __construct(private readonly Made $made, array $payload)
    {
        $this->gather($payload);
        foreach ($this->money as $code => $set) if (count($set) > 1) $this->near[] = [$set, true, false, [(string) $code]];
    }

    /**
     * @param  list<string>  $told  ملاحظاتُ الملخّص السابق: رقمٌ لم نجده أمس لا يصير معلوماً لأن النموذجَ قرأه في ملخّصه هو
     * @param  list<string>  $proposed  أسطرٌ تقترح ولا تروي
     */
    public static function note(string $text, array $payload, array $told = [], array $proposed = []): ?string
    {
        $found = (new self(Made::from('', $payload), $payload))->strange($text, $proposed);
        $old = [];
        foreach ($told as $t) if (str_starts_with($t, self::NOTE)) array_push($old, ...array_map(FigureCheck::normalise(...), FigureCheck::numbersIn($t)));
        if ($old !== []) {
            unset($payload['previous_summary']);
            foreach ((new self(Made::from('', $payload), $payload))->strange($text, $proposed) as $as) {
                if (in_array(FigureCheck::normalise(FigureCheck::numbersIn($as)[0] ?? ''), $old, true)) $found[] = $as;
            }
        }
        $found = array_values(array_unique($found));

        return $found === [] ? null : self::NOTE . CheckList::some($found) . '.';
    }

    /** @param list<string> $proposed @return list<string> */
    private function strange(string $text, array $proposed): array
    {
        $out = [];
        foreach (preg_split('/\R+/u', $text) ?: [] as $line) {
            $strange = $this->made->strangeIn($line);
            if ($strange === []) continue;
            $fold = Text::fold($line);
            $own = self::numbers($line);
            foreach ($strange as $as) {
                $written = FigureCheck::numbersIn($as)[0] ?? null;
                $n = $written === null ? null : FigureCheck::normalise($written);
                if ($n === null) { $out[] = $as; continue; }
                $at = mb_strpos($fold, Text::fold($written));
                $after = $at === false ? '' : mb_substr($fold, $at + mb_strlen($written));
                $scale = preg_match(self::THOUSAND, $after) === 1 ? 1000 : (preg_match(self::MILLION, $after) === 1 ? 1000000 : 1);
                $percent = preg_match(self::PERCENT, $after) === 1;
                if (! $percent && $scale === 1 && abs((float) $n) < 100 && ! str_contains($n, '.') && abs((float) $n) <= $this->most && preg_match('/\p{L}|[$€£]/u', $as) !== 1
                    && FigureCheck::currenciesNamed(mb_substr($after, 0, 10)) === [] && ($at === false || FigureCheck::currenciesNamed(mb_substr($fold, max(0, $at - 5), min(5, $at))) === [])) continue;
                if ($at !== false && in_array($line, $proposed, true) && preg_match(self::PROPOSED, mb_substr($fold, 0, $at)) === 1) continue;
                $places = strlen((string) strrchr($n, '.')) ?: 1;
                $rest = [];
                foreach (self::apart(array_values(array_filter($own, fn (array $x) => $x[0] !== (float) $n))) as [$set, $in]) if (count($set) > 1) $rest[] = [$set, true, true, $in];
                $in = $percent ? [] : (array_values(array_filter($own, fn (array $x) => $x[0] === (float) $n))[0][1] ?? []);
                if (! $percent && $in === [] && preg_match(self::AVERAGE, $fold) === 1 && $this->isAverage((float) $n, $places - 1)) continue;
                if (! $this->computed(abs((float) $n) * $scale, $places - 1, $percent, $rest, $in)) $out[] = $as . ($percent && ! str_contains($as, '%') ? '%' : '');
            }
        }

        return $out;
    }

    /**
     * @param  list<array{list<float>, bool, bool, list<string>}>  $also
     * @param  list<string>  $in  عملةُ الرقم إن قيلت
     */
    private function computed(float $n, int $places, bool $percent, array $also, array $in): bool
    {
        $is = fn (float $v) => abs(round(abs($v), $places) - $n) < 0.000001;
        if (array_filter($this->said, $is) !== []) return true;
        foreach ([...$this->near, ...$also] as [$set, $adds, $shares, $of]) {
            if ($in !== [] && $of !== [] && array_intersect($in, $of) === []) continue;
            if ($adds && ($is(array_sum($set) / count($set)) || $is(array_sum($set)))) return true;
            if (count($set) > self::NEAR) continue;
            foreach ($set as $i => $a) {
                if (floor($a) !== $a && $is($a)) return true;   // «نحو 19» من 18.57
                if ($percent && $shares && abs($a) <= 1 && $is($a * 100)) return true;
                foreach ($set as $j => $b) {
                    if ($i === $j) continue;
                    if ($is($a - $b) || ($adds && $i < $j && $is($a + $b))) return true;
                    if ($percent && $shares && $b != 0.0 && ($is($a / $b * 100) || $is(($a - $b) / $b * 100))) return true;
                    if ($adds && $i < $j) for ($k = $j + 1; $k < count($set); $k++) if ($is($a + $b + $set[$k])) return true;
                }
            }
        }

        return false;
    }

    /** حاصلُ قسمة حقيقةٍ على حقيقة. وما كثرت حقائقُه خرج منه كلُّ رقم، فلا يُقبل */
    private function isAverage(float $n, int $places): bool
    {
        $all = array_values(array_unique($this->facts));
        if (count($all) > 3 * self::NEAR) return false;
        foreach ($all as $a) foreach ($all as $b) if ($b > 1.0 && $a > $b && abs(round($a / $b, $places) - $n) < 0.000001) return true;

        return false;
    }

    /** أرقامُ كلِّ كائن، وكلِّ عمودٍ في قائمة. وصفُّ القائمة لا يُجمع: ساعاتُه وتقدّمُه وحدتان @param array<array-key, mixed> $part */
    private function gather(array $part, bool $inList = false, ?float $total = null): void
    {
        $total = is_numeric($part['total'] ?? null) ? (float) $part['total'] : $total;
        $columns = $facts = [];
        $list = array_is_list($part);
        if ($list) $this->most = max($this->most, count($part));
        foreach ($part as $k => $v) {
            if (is_string($v)) foreach (preg_split('/\R+|[.!?؟](?=\s|$)/u', $v) ?: [] as $line) $this->most = max($this->most, 1 + (int) preg_match_all('/[،,؛;](?!\d)(?: ?و)?| و(?=\p{L})/u', $line));
            if (is_array($v)) {
                $this->gather($v, $list, $total);
                if ($list) foreach ($v as $key => $cell) if (! is_array($cell)) $columns[$key][] = [$cell, self::currencyOf($v, $key)];
            } elseif (is_numeric($v)) {
                if ((float) $v >= 0) $facts[] = [(float) $v, self::currencyOf($part, $k)];   // «-20» فرقٌ محسوبٌ سلفاً لا كمّيّةٌ يُنسب إليها
            } elseif (is_string($v)) {
                $this->money($v);
                if ($list) $columns[''][] = [$v, []];
            }
        }
        $sets = $inList ? [] : self::apart($facts);
        if (! $inList) array_push($this->facts, ...array_column($facts, 0));
        foreach ($sets as [$set, $in]) {
            if (count($set) < 2) continue;
            $this->near[] = [$set, false, true, $in];
            $this->ofWhole($set, count($sets) > 1 ? null : $total, $in);
        }
        foreach ($columns as $key => $cells) {
            $plain = array_column($cells, 0);
            if ($plain === range(1, count($plain))) continue;
            $said = array_filter($plain, fn ($c) => is_string($c) && ! is_numeric($c));
            $sets = self::apart(array_merge(...array_map(fn (array $c) => self::numbers(...$c), $cells)));
            foreach ($sets as [$set, $in]) {
                if (count($set) < 2) continue;
                $this->near[] = [$set, true, false, $in];
                if ($said !== []) continue;
                $this->near[] = [array_values(array_unique([$set[0], $set[count($set) - 1], max($set), min($set)])), false, true, $in];
                $this->ofWhole($set, count($sets) > 1 ? null : $total, $in);
            }
        }
    }

    /** نصيبُ كلِّ واحدٍ من مجموع أخوته، ومن الإجماليّ المذكور فوقهم @param list<float> $set @param list<string> $in */
    private function ofWhole(array $set, ?float $total, array $in): void
    {
        if (count($set) > self::NEAR) return;
        foreach ($set as $one) foreach (array_unique([(float) array_sum($set), ...($total === null ? [] : [$total])]) as $whole) $this->near[] = [[$one, $whole], false, true, $in];
    }

    private function money(string $text): void
    {
        $rates = $rest = [];
        foreach (FigureCheck::numbersIn($text) as $n) {
            $at = strpos($text, $n);
            $value = (float) FigureCheck::normalise($n);
            if ($at !== false && preg_match(self::PERCENT, Text::fold(substr($text, $at + strlen($n)))) === 1) $rates[] = $value / 100;
            else $rest[] = $value;
            $in = $at === false ? [] : FigureCheck::currenciesNamed((string) mb_strcut(substr($text, $at + strlen($n)), 0, 14));
            if ($in !== []) $this->money[$in[0]][] = $value;
        }
        foreach ($rates as $r) foreach ($rest as $v) array_push($this->said, $v * $r, $v * (1 - $r), $v * (1 + $r));
    }

    /**
     * الأرقامُ مفرّقةً بعملاتها متى كانت عملتين فأكثر. وما لا عملةَ له وحدَه: لا يُعرف إلى أيّها يُجمع.
     *
     * @param  list<array{float, list<string>}>  $numbers
     * @return list<array{list<float>, list<string>}>
     */
    private static function apart(array $numbers): array
    {
        $sets = $none = [];
        foreach ($numbers as [$n, $in]) {
            if ($in === []) { $none[] = $n; continue; }
            foreach ($sets as $i => [, $of]) {
                // «دينار» قد يكون الكويتيَّ: يبقى المشتركُ بينهما
                if (($both = array_values(array_intersect($of, $in))) === []) continue;
                $sets[$i][0][] = $n;
                $sets[$i][1] = $both;
                continue 2;
            }
            $sets[] = [[$n], $in];
        }
        // عملةٌ واحدةٌ ومعها أعدادٌ بلا عملة: كما كُتبت، بترتيبها
        if (count($sets) < 2) return $numbers === [] ? [] : [[array_column($numbers, 0), $none === [] ? $sets[0][1] : []]];

        return $none === [] ? $sets : [...$sets, [$none, []]];
    }

    /** عملةُ خانةٍ: مفتاحُها رمزُ عملة («KWD» ⇒ 140)، أو خانةُ العملة في صفّها @param array<array-key, mixed> $row @return list<string> */
    private static function currencyOf(array $row, int|string $key): array
    {
        if (is_string($key) && preg_match('/^[A-Z]{3}$/', $key) === 1 && ($in = FigureCheck::currenciesNamed($key)) !== []) return $in;
        if (is_string($key) && preg_match(self::COUNTED, $key) === 1) return [];

        return is_string($row['currency'] ?? null) ? FigureCheck::currenciesNamed($row['currency']) : [];
    }

    /**
     * كلُّ رقمٍ وعملتُه: المكتوبةُ بعده قبل الرقم التالي، وإلا فالملاصقةُ قبله («$260»).
     *
     * @param  list<string>  $of  عملةُ صفِّه
     * @return list<array{float, list<string>}>
     */
    private static function numbers(mixed $v, array $of = []): array
    {
        if (is_int($v) || is_float($v)) return [[(float) $v, $of]];
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}/', $v) === 1) return [];
        $out = [];
        $from = 0;
        foreach (FigureCheck::numbersIn($v) as $written) {
            $n = FigureCheck::normalise($written);
            $at = strpos($v, $written, $from);
            if ($n === null) continue;
            if ($at === false) { $out[] = [(float) $n, $of]; continue; }
            $before = (string) mb_strcut(substr($v, $from, $at - $from), max(0, $at - $from - 8));
            $from = $at + strlen($written);
            $after = (preg_split('/\p{N}|[،,؛;.](?=\s|$)|\s(?:و|and\s|ثم\s)|[$€£¥]\s?(?=\p{N})/u', (string) mb_strcut(substr($v, $from), 0, 30)) ?: [''])[0];
            $in = FigureCheck::currenciesNamed($after);
            if ($in === []) $in = FigureCheck::currenciesNamed((string) preg_replace('/^.*[\s،,](?=\S+\s?$)/us', '', $before));
            $out[] = [(float) $n, $in === [] ? $of : $in];
        }

        return $out;
    }
}
