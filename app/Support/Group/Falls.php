<?php

namespace App\Support\Group;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;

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
    /** أكثرُ ما يُفكّ من السطور. وما زاد يُردّ عند كتابته (`isTooLong`) ويوقف القوائم، ولا يُجمع بعضُه إلى بعض: الجمعُ يُخفي ما يتوازن مع ماذا */
    public const MOST = 18;

    /** أكثرُ ما يُجرَّب من الوجوه. وما زاد لا يُعرف */
    private const TRIES = 300000;

    /** @var array<int, list<int>> أصغرُ ما يتوازن، بأوّل سطرٍ فيه */
    private array $least = [];

    /** @var array<int, array<string, array{worth: BigDecimal, result: BigDecimal}>|null> */
    private array $known = [];

    private int $tries = 0;

    /**
     * @param  list<array{company: string, family: 'balance'|'equity'|'result', v: BigDecimal}>  $lines  و`v` مدينٌ ناقص دائن. والشركةُ فراغٌ لما لم يُسمَّ
     * @param  list<int>  $whole  مبالغُها بأصغر منازلها
     */
    private function __construct(private readonly array $lines, array $whole, private readonly ?string $subject)
    {
        $sums = [0];
        $has = [false];
        foreach ($whole as $top => $v) {
            $bit = 1 << $top;
            for ($m = $bit; $m < 2 * $bit; $m++) {
                $sums[$m] = $sums[$m ^ $bit] + $v;
                $in = false;
                for ($left = $m; $left !== 0 && ! $in; $left &= $left - 1) $in = $has[$m ^ ($left & -$left)];
                if (! $in && $sums[$m] === 0) {
                    $this->least[$m & -$m][] = $m;
                    $in = true;
                }
                $has[$m] = $in;
            }
        }
    }

    /** أطولُ من أن يُعرف على من يقع؟ وبلا ملكيّةٍ الدخلُ وحدَه يقول، فلا حدّ @param array<string, mixed> $e */
    public static function isTooLong(array $e, GroupLines $of): bool
    {
        $lines = self::read($e, $of);

        return count($lines) > self::MOST && self::isMixed($e, $lines);
    }

    /** @param array<string, mixed> $e @return list<array{company: string, family: 'balance'|'equity'|'result', v: BigDecimal}> */
    private static function read(array $e, GroupLines $of): array
    {
        $lines = [];
        foreach ($e['lines'] as $l) {
            $v = BigDecimal::of($l['debit'])->minus($l['credit']);
            $place = $of->place($l['line']);
            if (! $v->isZero()) $lines[] = ['company' => (string) $l['company'], 'family' => GroupLines::isBalance($place) ? 'balance' : (GroupLines::isResult($place) ? 'result' : 'equity'), 'v' => $v];
        }

        return $lines;
    }

    /** @param array<string, mixed> $e @param list<array{company: string, family: 'balance'|'equity'|'result', v: BigDecimal}> $lines */
    private static function isMixed(array $e, array $lines): bool
    {
        return $e['kind'] === Entries::INVESTMENT || in_array('equity', array_column($lines, 'family'), true);
    }

    /**
     * @param  array<string, mixed>  $e  بسطوره كما كُتبت، متوازناً
     * @return array<string, array{worth: BigDecimal, result: BigDecimal}>|null الشركةُ ⇒ ما يقع عليها (وفراغٌ لما لم يُسمَّ). و`null` لا يُعرف
     */
    public static function of(array $e, GroupLines $of): ?array
    {
        $subject = $e['kind'] === Entries::INVESTMENT ? (string) $e['subject'] : null;
        $lines = self::read($e, $of);
        if (! self::isMixed($e, $lines)) return self::ruled($lines, null);
        $all = array_column($lines, 'v');
        if (count($lines) > self::MOST || ! BigDecimal::sum(BigDecimal::zero(), ...$all)->isZero()) return null;
        $scale = max(0, ...array_map(fn (BigDecimal $v) => $v->strippedOfTrailingZeros()->getScale(), $all));
        $whole = array_map(fn (BigDecimal $v) => $v->toScale($scale)->getUnscaledValue(), $all);
        if (BigDecimal::sum(BigDecimal::zero(), ...array_map(fn (BigInteger $v) => $v->abs(), $whole))->isGreaterThan(PHP_INT_MAX)) return null;

        return (new self($lines, array_map(fn (BigInteger $v) => $v->toInt(), $whole), $subject))->split((1 << count($lines)) - 1);
    }

    /**
     * ما يُجمَّد مع القيد ويُعرض على المعتمد، بلا ما لا أثرَ له. وربحُ ما حُمل من فترةٍ سابقة ليس من ربح هذه.
     *
     * @param  array<string, array{worth: BigDecimal, result: BigDecimal}>  $falls
     * @return list<array{company: ?string, worth: string, result: string}>
     */
    public static function told(array $falls, bool $carried): array
    {
        $out = [];
        foreach ($falls as $c => $x) {
            [$worth, $result] = [$x['worth']->isZero() ? '0' : (string) $x['worth'], $carried || $x['result']->isZero() ? '0' : (string) $x['result']];
            if ($worth !== '0' || $result !== '0') $out[] = ['company' => (string) $c === '' ? null : (string) $c, 'worth' => $worth, 'result' => $result];
        }

        return $out;
    }

    /** @return array<string, array{worth: BigDecimal, result: BigDecimal}>|null */
    private function split(int $left): ?array
    {
        if ($left === 0) return [];
        if (array_key_exists($left, $this->known)) return $this->known[$left];
        $out = null;
        foreach ($this->least[$left & -$left] ?? [] as $m) {
            if (($m & $left) !== $m) continue;
            if (++$this->tries > self::TRIES) return $this->known[$left] = null;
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
