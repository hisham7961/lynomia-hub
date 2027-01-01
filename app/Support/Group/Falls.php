<?php

namespace App\Support\Group;

use Brick\Math\BigDecimal;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Consolidation/Working/GroupEntries.php (about)
 *
 * **على من يقع ما يفعله قيدُ المجموعة في صافي الأصول؟** من سطوره لا من نوعه. ما يزيده القيدُ في الأصول ناقصِ الالتزامات هو ما
 * تقوله سطورُ الدخل والملكيّة، فيُوزَّع كلُّه على الشركات ولا يبقى منه شيء:
 *
 *   دخلٌ مقابلَ رصيد      على صاحبة الدخل: ربحٌ لم يتحقّق ينقص من البائعة وإن كانت البضاعةُ عند غيرها
 *   ملكيّةٌ مقابلَ رصيد     على من عندها الرصيد: توزيعٌ في الطريق نقدُ من ينتظره
 *   دخلٌ مقابلَ ملكيّة      لا أحد: توزيعٌ وصل لم يغيّر أصلاً. ورصيدٌ مقابلَ رصيدٍ كذلك
 *
 * والقيدُ قد يجمع أموراً، فيُفكّ إلى أصغر ما يتوازن منه، ويُحكم في كلٍّ وحدَه: فهو في قيدٍ كما هو في قيدين. وإن فُكّ بأكثر من
 * وجهٍ واختلف الجواب فلا جواب، ولا تخرج القوائم. وشراءُ الشركة (`subject`) من شأن المجموعة لا من نصيب غيرها فيها.
 */
final class Falls
{
    /** أكثرُ ما يُفكّ من السطور. وما زاد تُجمع سطورُ كلِّ شركةٍ فيه */
    private const MOST = 12;

    /** @var array<int, BigDecimal> */
    private array $sums = [];

    /** @var list<int> أصغرُ ما يتوازن */
    private array $least = [];

    /** @var array<int, array<string, array{worth: BigDecimal, result: BigDecimal}>|null> */
    private array $known = [];

    /** @param list<array{company: string, family: 'balance'|'equity'|'result', v: BigDecimal}> $lines و`v` مدينٌ ناقص دائن. والشركةُ فراغٌ لما لم يُسمَّ */
    private function __construct(private readonly array $lines, private readonly ?string $subject)
    {
        $n = count($lines);
        $this->sums[0] = BigDecimal::zero();
        $zero = [];
        for ($m = 1; $m < (1 << $n); $m++) {
            $top = strlen(decbin($m)) - 1;
            $this->sums[$m] = $this->sums[$m ^ (1 << $top)]->plus($lines[$top]['v']);
            if ($this->sums[$m]->isZero()) $zero[$m] = substr_count(decbin($m), '1');
        }
        asort($zero);
        foreach (array_keys($zero) as $m) {
            foreach ($this->least as $x) if (($m & $x) === $x) continue 2;
            $this->least[] = $m;
        }
    }

    /**
     * @param  array<string, mixed>  $e  بسطوره كما كُتبت، متوازناً
     * @return array<string, array{worth: BigDecimal, result: BigDecimal}>|null الشركةُ ⇒ ما يقع عليها (وفراغٌ لما لم يُسمَّ). و`null` لا يُعرف
     */
    public static function of(array $e, GroupLines $of): ?array
    {
        $subject = $e['kind'] === Entries::INVESTMENT ? (string) $e['subject'] : null;
        $lines = [];
        foreach ($e['lines'] as $l) {
            $v = BigDecimal::of($l['debit'])->minus($l['credit']);
            $place = $of->place($l['line']);
            if (! $v->isZero()) $lines[] = ['company' => (string) $l['company'], 'family' => GroupLines::isBalance($place) ? 'balance' : (GroupLines::isResult($place) ? 'result' : 'equity'), 'v' => $v];
        }
        // بلا ملكيّةٍ الدخلُ وحدَه يقول، أيّاً كان التفكيك
        if ($subject === null && ! in_array('equity', array_column($lines, 'family'), true)) return self::ruled($lines, null);
        if (count($lines) > self::MOST) {
            $some = [];
            foreach ($lines as $l) {
                $k = $l['company'] . $l['family'] . $l['v']->getSign();
                $some[$k] = ['v' => ($some[$k]['v'] ?? BigDecimal::zero())->plus($l['v'])] + $l;
            }
            $lines = array_values($some);
        }
        if (count($lines) > self::MOST || ! BigDecimal::sum(BigDecimal::zero(), ...array_column($lines, 'v'))->isZero()) return null;

        return (new self($lines, $subject))->split((1 << count($lines)) - 1);
    }

    /** @return array<string, array{worth: BigDecimal, result: BigDecimal}>|null */
    private function split(int $left): ?array
    {
        if ($left === 0) return [];
        if (array_key_exists($left, $this->known)) return $this->known[$left];
        $first = $left & -$left;
        $out = null;
        foreach ($this->least as $m) {
            if (($m & $first) === 0 || ($m & $left) !== $m) continue;
            $one = self::ruled(array_values(array_filter($this->lines, fn (int $n) => ($m >> $n & 1) === 1, ARRAY_FILTER_USE_KEY)), $this->subject);
            $rest = $one === null ? null : $this->split($left ^ $m);
            if ($one === null || $rest === null) return $this->known[$left] = null;
            $both = self::plus($one, $rest);
            if ($out !== null && ! self::isSame($out, $both)) return $this->known[$left] = null;
            $out = $both;
        }

        return $this->known[$left] = $out;
    }

    /**
     * ما يتوازن وحدَه، أو قيدٌ بلا ملكيّة.
     *
     * @param  list<array{company: string, family: 'balance'|'equity'|'result', v: BigDecimal}>  $lines
     * @return array<string, array{worth: BigDecimal, result: BigDecimal}>|null
     */
    private static function ruled(array $lines, ?string $subject): ?array
    {
        $of = ['balance' => [], 'equity' => [], 'result' => []];
        foreach ($lines as $l) $of[$l['family']][$l['company']] = ($of[$l['family']][$l['company']] ?? BigDecimal::zero())->plus($l['family'] === 'balance' ? $l['v'] : $l['v']->negated());
        ['balance' => $held, 'equity' => $equity, 'result' => $earned] = $of;
        $say = function (array $worth) use ($earned): array {
            $out = [];
            foreach ($worth + $earned as $c => $x) $out[(string) $c] = ['worth' => $worth[$c] ?? BigDecimal::zero(), 'result' => $earned[$c] ?? BigDecimal::zero()];

            return $out;
        };
        // شهرةُ الشركة ومصروفُها عندها وحدَها من شأن من اشتراها
        if ($equity === []) return $subject !== null && array_keys($held + $earned) === [$subject] ? [] : $say($earned);
        if ($held === []) return $say([]);
        if ($subject !== null) {
            unset($held[$subject], $earned[$subject]);
            foreach ($earned as $c => $v) $held[$c] = ($held[$c] ?? BigDecimal::zero())->plus($v);

            return array_map(fn (string $c) => ['worth' => $held[$c], 'result' => $earned[$c] ?? BigDecimal::zero()], array_combine(array_map('strval', array_keys($held)), array_map('strval', array_keys($held))));
        }
        $one = count($held) === 1;
        if (isset($equity['']) && ! $one) return null;
        if ($earned === []) return $say($held);
        // الثلاثةُ في أصغرِ ما يتوازن: توزيعٌ وصل بعضُه، أو ربحٌ فوق توزيع
        $sum = fn (array $x) => BigDecimal::sum(BigDecimal::zero(), ...array_values($x));
        [$r, $q] = [$sum($earned), $sum($equity)];
        $way = fn (array $x) => array_values(array_unique(array_map(fn (BigDecimal $v) => $v->getSign(), array_values($x))));
        if (count($way($earned)) > 1 || $q->isZero()) return null;
        if ($r->getSign() === $q->getSign()) {
            if (! $one) return null;
            $c = (string) array_key_first($held);

            return $say([$c => ($earned[$c] ?? BigDecimal::zero())->plus($q)] + $earned);
        }
        if ($r->abs()->isLessThanOrEqualTo($q->abs())) return count($way($held)) === 1 ? $say($held) : null;

        return count($earned) === 1 ? $say([(string) array_key_first($earned) => $r->plus($q)]) : null;
    }

    /**
     * @param  array<string, array{worth: BigDecimal, result: BigDecimal}>  $a
     * @param  array<string, array{worth: BigDecimal, result: BigDecimal}>  $b
     * @return array<string, array{worth: BigDecimal, result: BigDecimal}>
     */
    private static function plus(array $a, array $b): array
    {
        foreach ($b as $c => $x) $a[$c] = isset($a[$c]) ? ['worth' => $a[$c]['worth']->plus($x['worth']), 'result' => $a[$c]['result']->plus($x['result'])] : $x;

        return $a;
    }

    /**
     * @param  array<string, array{worth: BigDecimal, result: BigDecimal}>  $a
     * @param  array<string, array{worth: BigDecimal, result: BigDecimal}>  $b
     */
    private static function isSame(array $a, array $b): bool
    {
        foreach (array_keys($a + $b) as $c) foreach (['worth', 'result'] as $k) if (! ($a[$c][$k] ?? BigDecimal::zero())->isEqualTo($b[$c][$k] ?? BigDecimal::zero())) return false;

        return true;
    }
}
