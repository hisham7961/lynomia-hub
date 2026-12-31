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
 * والعددُ الصغيرُ بلا وحدةٍ («ثلاثة عوائق») لا يُفحص: يعدّ القارئُ ما لا يُعدّ في البيانات.
 */
final class FiguresFromTheData
{
    public const NOTE = 'أرقام لم نجدها في البيانات ولا تُحسب منها: ';

    /** ما زاد من الأرقام المتجاورة على هذا يُنتج أيَّ نسبة */
    private const NEAR = 8;

    private const PERCENT = '/^\s*(?:%|٪|بالم[ئاي]*ه|في الم[ئاي]*ه|percent)/u';

    /** رقمٌ يُقترح لا رقمٌ يُروى: «ارفعه إلى 80%»، «خلال 120 يوماً» */
    private const PROPOSED = '/(?:الي|حتي|خلال|بحدود|هدف\p{L}*|لا (?:يقل|يزيد|تقل|تزيد) عن)(?: \p{L}+)? ?$/u';

    private const THOUSAND = '/^ ?(?:الف|الاف|k)(?!\p{L})/u';

    private const MILLION = '/^ ?(?:مليون|ملايين|m)(?!\p{L})/u';

    /** @var list<array{list<float>, bool, bool}> الأرقامُ المتجاورة، أتُجمع؟ أتُنسب؟ */
    private array $near = [];

    /** @var array<string, list<float>> */
    private array $money = [];

    /** @var list<float> ما قاله كلامٌ ولم يحسبه: «خصمت 5% من 800» = 40 و760 */
    private array $said = [];

    /** @param array<array-key, mixed> $payload ما أُرسل للنموذج */
    private function __construct(private readonly Made $made, array $payload)
    {
        $this->gather($payload);
        foreach ($this->money as $set) if (count($set) > 1) $this->near[] = [$set, true, false];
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
            $own = array_map(floatval(...), array_filter(array_map(FigureCheck::normalise(...), FigureCheck::numbersIn($line)), fn (?string $n) => $n !== null));
            foreach ($strange as $as) {
                $written = FigureCheck::numbersIn($as)[0] ?? null;
                $n = $written === null ? null : FigureCheck::normalise($written);
                if ($n === null) { $out[] = $as; continue; }
                $at = mb_strpos($fold, Text::fold($written));
                $after = $at === false ? '' : mb_substr($fold, $at + mb_strlen($written));
                $scale = preg_match(self::THOUSAND, $after) === 1 ? 1000 : (preg_match(self::MILLION, $after) === 1 ? 1000000 : 1);
                $percent = preg_match(self::PERCENT, $after) === 1;
                if (! $percent && $scale === 1 && abs((float) $n) < 100 && preg_match('/\p{L}|[$€£]/u', $as) !== 1
                    && FigureCheck::currenciesNamed(mb_substr($after, 0, 10)) === [] && ($at === false || FigureCheck::currenciesNamed(mb_substr($fold, max(0, $at - 5), min(5, $at))) === [])) continue;
                if ($at !== false && in_array($line, $proposed, true) && preg_match(self::PROPOSED, mb_substr($fold, 0, $at)) === 1) continue;
                $places = strlen((string) strrchr($n, '.')) ?: 1;
                $rest = array_values(array_diff($own, [(float) $n]));
                if (! $this->computed(abs((float) $n) * $scale, $places - 1, $percent, count($rest) > 1 ? [[$rest, true, true]] : [])) $out[] = $as . ($percent && ! str_contains($as, '%') ? '%' : '');
            }
        }

        return $out;
    }

    /** @param list<array{list<float>, bool, bool}> $also */
    private function computed(float $n, int $places, bool $percent, array $also): bool
    {
        $is = fn (float $v) => abs(round(abs($v), $places) - $n) < 0.000001;
        if (array_filter($this->said, $is) !== []) return true;
        foreach ([...$this->near, ...$also] as [$set, $adds, $shares]) {
            if ($adds && ($is(array_sum($set) / count($set)) || $is(array_sum($set)))) return true;
            if (count($set) > self::NEAR) continue;
            foreach ($set as $i => $a) {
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

    /** أرقامُ كلِّ كائن، وكلِّ عمودٍ في قائمة. وصفُّ القائمة لا يُجمع: ساعاتُه وتقدّمُه وحدتان @param array<array-key, mixed> $part */
    private function gather(array $part, bool $inList = false, ?float $total = null): void
    {
        $total = is_numeric($part['total'] ?? null) ? (float) $part['total'] : $total;
        $columns = $facts = [];
        $list = array_is_list($part);
        foreach ($part as $k => $v) {
            if (is_array($v)) {
                $this->gather($v, $list, $total);
                if ($list) foreach ($v as $key => $cell) if (! is_array($cell)) $columns[$key][] = $cell;
            } elseif (is_numeric($v)) {
                if ((float) $v >= 0) $facts[] = (float) $v;   // «-20» فرقٌ محسوبٌ سلفاً لا كمّيّةٌ يُنسب إليها
            } elseif (is_string($v)) {
                $this->money($v);
                if ($list) $columns[''][] = $v;
            }
        }
        if (! $inList && count($facts) > 1) {
            $this->near[] = [$facts, false, true];
            $this->ofWhole($facts, $total);
        }
        foreach ($columns as $key => $cells) {
            if ($cells === range(1, count($cells))) continue;
            $said = array_filter($cells, fn ($c) => is_string($c) && ! is_numeric($c));
            $set = array_values(array_merge(...array_map(self::numbers(...), $cells)));
            if (count($set) < 2) continue;
            $this->near[] = [$set, true, false];
            if ($said === []) $this->near[] = [array_values(array_unique([$set[0], $set[count($set) - 1], max($set), min($set)])), false, true];
            if ($said === []) $this->ofWhole($set, $total);
        }
    }

    /** نصيبُ كلِّ واحدٍ من مجموع أخوته، ومن الإجماليّ المذكور فوقهم @param list<float> $set */
    private function ofWhole(array $set, ?float $total): void
    {
        if (count($set) > self::NEAR) return;
        foreach ($set as $one) foreach (array_unique([(float) array_sum($set), ...($total === null ? [] : [$total])]) as $whole) $this->near[] = [[$one, $whole], false, true];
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

    /** @return list<float> */
    private static function numbers(mixed $v): array
    {
        if (is_int($v) || is_float($v)) return [(float) $v];
        if (! is_string($v) || preg_match('/^\d{4}-\d{2}/', $v) === 1) return [];

        return array_values(array_map(floatval(...), array_filter(array_map(FigureCheck::normalise(...), FigureCheck::numbersIn($v)), fn (?string $n) => $n !== null)));
    }
}
