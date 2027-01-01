<?php

namespace App\Support\Insights\Strategy\Capital;

use App\Models\Strategy\CapitalOption;
use App\Models\Strategy\CapitalTie;
use App\Support\Group\GroupRates;
use App\Support\Money\CurrencyCode;
use App\Support\Money\MissingExchangeRateException;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Strategy/Group/{CapitalScore,CapitalBeside}.php
 *
 * **ترتيبُ خياراتٍ من شركاتٍ عدّة**: بكم سنةً يعود ما وُضع، من رقمين كتبهما صاحبُ الخيار. نسبةٌ لا تتبع العملة، فلا يلزم
 * الترتيبَ سعرُ صرف. وما لا يُعرف عائدُه لا رتبةَ له، ولا يُحسب صفراً. ولا وزنَ يختاره النظام.
 *
 * والصلاتُ تدخل الحساب: الشيءُ الواحد يُحسب مرّة، والبديلان لا يُجمعان ولا يُؤخذان معاً، وما يلزمه غيرُه لا يتّسع له المتاحُ إلا معه.
 *
 * يُعطى ما يراه القارئُ وحدَه: ما لا يراه لا يمسّ رتبةً ولا مجموعاً ولا يُذكر.
 */
final class CapitalOrder
{
    /**
     * @param  Collection<int, object>  $options خياراتُ رأس المال
     * @param  list<CapitalTie>  $ties
     * @return array{rows: list<array{option: CapitalOption, rank: ?int, years: ?string, need: ?string, why: ?string, fits: ?bool, ties: list<array{id: int, kind: string, said: string, note: ?string, with: string}>}>, total: ?string, missing: list<string>, left: ?string}
     */
    public static function of(Collection $options, string $currency, ?BigDecimal $available, string $day, ?GroupRates $rates = null, array $ties = []): array
    {
        $rates ??= new GroupRates();
        $decimals = CurrencyCode::decimals($currency);
        $rows = $missing = [];
        foreach ($options as $o) {
            if (! $o instanceof CapitalOption) continue;
            $years = null;
            $why = null;
            if ($o->yearly_return === null) $why = 'لم يُكتب كم يعود في السنة';
            elseif (BigDecimal::of($o->need)->isZero()) $years = BigDecimal::zero();
            elseif (BigDecimal::of($o->yearly_return)->isZero()) $why = 'لا يعود منه شيء، كما كُتب';
            else $years = BigDecimal::of($o->need)->dividedBy($o->yearly_return, 6, RoundingMode::HalfUp);
            try {
                $need = BigDecimal::of($o->need)->multipliedBy($rates->on($o->currency, $currency, $day))->toScale($decimals, RoundingMode::HalfUp);
            } catch (MissingExchangeRateException) {
                $need = null;
                $missing[$o->currency] = "لا سعرَ مسجَّلاً من {$o->currency} إلى {$currency} ليوم {$day}";
            }
            $rows[] = ['option' => $o, 'years' => $years, 'need' => $need, 'why' => $why];
        }
        usort($rows, fn (array $a, array $b) => [$a['years'] === null, 0] <=> [$b['years'] === null, 0] ?: ($a['years'] !== null && $b['years'] !== null ? $a['years']->compareTo($b['years']) : 0) ?: strcmp($a['option']->title, $b['option']->title) ?: strcmp((string) $a['option']->id, (string) $b['option']->id));
        $needs = [];
        foreach ($rows as $r) $needs[(string) $r['option']->id] = $r['need'];
        $u = self::units($needs, $ties);
        $total = BigDecimal::zero();
        foreach ($u['cost'] as $of => $c) {
            if ($c !== null) $total = $total->plus($c);
            elseif ($u['why'][$of] !== null) $missing[] = $u['why'][$of];
        }
        foreach ($u['either'] as $said) $missing[] = $said;
        $left = $available;
        $fits = [];
        // ما لا رتبةَ له لا يأخذ من المتاح قبل غيره، إلا أن يلزم ما له رتبة
        if ($left !== null) foreach ($rows as $r) if ($r['years'] !== null && ! isset($fits[$of = $u['of'][(string) $r['option']->id]])) $left = self::fit($of, $u, $left, $fits);
        $out = [];
        $rank = $n = 0;
        $last = null;
        foreach ($rows as $r) {
            $n++;
            if ($r['years'] !== null && ($last === null || ! $r['years']->isEqualTo($last))) $rank = $n;   // المتساويان رتبةٌ واحدة
            $last = $r['years'];
            $out[] = ['option' => $r['option'], 'rank' => $r['years'] === null ? null : $rank, 'years' => $r['years'] === null ? null : (string) $r['years']->toScale(1, RoundingMode::HalfUp), 'need' => $r['need'] === null ? null : (string) $r['need'], 'why' => $r['why'], 'fits' => $fits[$u['of'][(string) $r['option']->id]] ?? null, 'ties' => CapitalTies::said($r['option'], $ties)];
        }

        return ['rows' => $out, 'total' => $missing === [] ? (string) $total->toScale($decimals) : null, 'missing' => array_values($missing), 'left' => $left === null ? null : (string) $left->toScale($decimals)];
    }

    /**
     * ما هو شيءٌ واحدٌ وحدةٌ واحدة: كلفتُها، وما يلزمها، وما هي بديلٌ عنه
     *
     * @param  array<string, ?BigDecimal>  $needs الخيارُ المطروح ⇒ ما يلزمه بعملة العرض
     * @param  list<CapitalTie>  $ties
     * @return array{of: array<string, string>, cost: array<string, ?BigDecimal>, why: array<string, ?string>, needs: array<string, list<string>>, against: array<string, list<string>>, stuck: array<string, true>, either: list<string>}
     */
    private static function units(array $needs, array $ties): array
    {
        $of = array_combine(array_keys($needs), array_map('strval', array_keys($needs)));
        $u = ['why' => [], 'needs' => [], 'against' => [], 'stuck' => [], 'either' => []];
        foreach ($ties as $t) {
            if ($t->kind !== 'same' || ! isset($of[$t->first_id], $of[$t->second_id])) continue;
            [$to, $from] = [$of[$t->first_id], $of[$t->second_id]];
            foreach ($of as $id => $x) if ($x === $from) $of[$id] = $to;
        }
        $cost = [];
        foreach ($of as $id => $x) {
            $one = ! array_key_exists($x, $cost);
            $u['why'][$x] ??= null;
            if (! $one && ($cost[$x] === null || $needs[$id] === null || ! $cost[$x]->isEqualTo($needs[$id]))) {
                // شيءٌ واحدٌ بمبلغين: لا يُقال أيُّهما كلفتُه
                if ($cost[$x] !== null && $needs[$id] !== null) $u['why'][$x] = 'خياران كُتب أنهما شيءٌ واحدٌ بمبلغين مختلفين';
                $cost[$x] = null;
            } elseif ($one) $cost[$x] = $needs[$id];
        }
        foreach ($ties as $t) {
            [$a, $b] = [$of[$t->first_id] ?? null, $of[$t->second_id] ?? null];
            if ($t->kind === 'same') {
                // أُخذ بمثله: لا يُعدّ مرّةً ثانية
                foreach ([[$a, $t->second], [$b, $t->first]] as [$x, $other]) if ($x !== null && $other->state === 'taken') [$cost[$x], $u['why'][$x], $u['stuck'][$x]] = [BigDecimal::zero(), null, true];
            } elseif ($t->kind === 'either') {
                if ($a !== null && $b !== null && $a !== $b) {
                    $u['against'][$a][] = $b;
                    $u['against'][$b][] = $a;
                    $u['either'][] = "«{$t->first->title}» أو «{$t->second->title}»، لا كلاهما";
                } else foreach ([[$a, $t->second], [$b, $t->first]] as [$x, $other]) if ($x !== null && $other->state === 'taken') $u['stuck'][$x] = true;
            } elseif ($a !== null) {
                if ($b !== null) $u['needs'][$a][] = $b;
                elseif (! in_array($t->second->state, ['taken', CapitalOption::OPEN], true)) $u['stuck'][$a] = true;   // رُدّ ما يقوم عليه
            }
        }

        return ['of' => $of, 'cost' => $cost] + $u;
    }

    /** أيتّسع المتاحُ لها ولكلِّ ما يلزمها؟ يُؤخذ معها أو لا تُؤخذ @param array<string, mixed> $u @param array<string, ?bool> $fits */
    private static function fit(string $of, array $u, BigDecimal $left, array &$fits): BigDecimal
    {
        $all = [$of => true];
        for ($next = [$of]; $next !== []; ) foreach ($u['needs'][array_shift($next)] ?? [] as $x) if (! isset($all[$x])) {
            $all[$x] = true;
            $next[] = $x;
        }
        $sum = BigDecimal::zero();
        $known = true;
        foreach (array_keys($all) as $x) {
            $x = (string) $x;
            $no = isset($u['stuck'][$x]) || ($fits[$x] ?? null) === false;
            foreach ($u['against'][$x] ?? [] as $y) $no = $no || isset($all[$y]) || ($fits[$y] ?? null) === true;
            if ($no) {
                $fits[$of] = false;

                return $left;
            }
            if (($fits[$x] ?? null) === true) continue;
            if ($u['cost'][$x] === null) $known = false;
            else $sum = $sum->plus($u['cost'][$x]);
        }
        if (! $known) return $left;      // ما لا يُعرف مبلغُه لا يُقال أيتّسع له
        if ($sum->isGreaterThan($left)) {
            $fits[$of] = false;

            return $left;
        }
        foreach (array_keys($all) as $x) $fits[$x] = true;

        return $left->minus($sum);
    }
}
