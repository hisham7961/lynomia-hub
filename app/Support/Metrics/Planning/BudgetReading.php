<?php

namespace App\Support\Metrics\Planning;

use App\Models\Budget;
use App\Models\User;
use App\Support\Metrics\Books\Books;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * **هل نحن على الموازنة، وهل نصل إليها؟**
 *
 * الحكمُ على الشهور المكتملة وحدَها: شهرٌ في نصفه ليس «متأخّراً». ويُقاس كلُّ شهرٍ بالنسخة النافذة فيه. والوصولُ من توقع ما بقي،
 * ومعه مداه؛ فما وقعت الموازنةُ داخل مداه «قد» نصل إليه، ولا نقول نعم ولا لا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Budgeting/{BudgetProgress,DifferenceParts}.php
 */
final class BudgetReading
{
    /** فرقٌ دون هذا «على الموازنة» */
    private const NEAR_PERCENT = 2;

    /**
     * @param  bool  $ahead  أمفعَّلٌ التوقعُ للشركة؟
     * @return array<string, mixed>
     */
    public static function for(?User $u, Track $t, ?Budget $b, string $year, bool $ahead = true, ?Levers $x = null): array
    {
        $why = BudgetPlan::denied($u);

        return self::of($t, $why === null ? $b : null, $year, $ahead, $why, $x);
    }

    /** @return array<string, mixed> */
    public static function of(Track $t, ?Budget $b, string $year, bool $ahead = true, ?string $hidden = null, ?Levers $x = null): array
    {
        $plan = $hidden === null ? BudgetPlan::inForce($b) : [];
        $months = BudgetPlan::months($year);
        $end = end($months);
        $out = ['state' => $t->state, 'reason' => $t->reason, 'basis' => $t->basis, 'label' => Basis::label($t->basis), 'definition' => Basis::ALL[$t->basis][1], 'company_id' => $t->companyId, 'currency' => $t->currency, 'year' => $year, 'as_of' => $t->asOf,
            'complete_through' => $t->through, 'notes' => $t->notes, 'budget' => $plan !== [], 'budget_reason' => $hidden, 'budget_id' => $hidden === null ? $b?->id : null, 'closed' => null, 'plan' => null, 'so_far' => null, 'left' => null, 'year_end' => null, 'year_reason' => null, 'trial' => null, 'parts' => null, 'parts_reason' => null,
            'forecast' => null, 'months' => []];
        if (! $t->isOk()) return $out;
        $cur = (string) $t->currency;
        $text = fn (?BigDecimal $v) => $v === null ? null : Money::of($v, $cur)->toString();
        if ($plan !== [] && CurrencyCode::iso($b?->currency) !== $cur) {
            $out['budget'] = false;
            $out['budget_reason'] = 'الموازنةُ مكتوبةٌ بعملةٍ غير عملة هذا الرقم (' . CurrencyCode::label($cur) . ')';
            $plan = [];
        }

        $h = $t->history();
        $running = in_array($h->next, $months, true);   // الشهرُ الجاري من هذه السنة، لا من التي قبلها
        $steps = $h->next > $end ? 0 : count(array_filter($months, fn (string $m) => $m >= $h->next));
        $f = $steps === 0 || ! $ahead || $h->next < $months[0] ? null : $t->forecast($steps);   // سنةٌ لم تبدأ: توقعُها يحمل ما قبلها، فلا يُجمع لها
        $next = [];
        foreach ($f['months'] ?? [] as $row) $next[$row['month']] = $row;

        $zero = BigDecimal::zero();
        $done = $was = $known = $planned = $zero;
        $judged = [];
        $unknown = null;
        foreach ($months as $m) {
            $actual = $t->actual($m);
            $over = $t->isOver($m);
            $p = $plan[$m] ?? null;
            if ($over && $actual === null) $unknown ??= $m;
            if ($over && $actual !== null) {
                $known = $known->plus($actual);
                if ($p !== null) {
                    $done = $done->plus($actual);
                    $was = $was->plus($p['amount']);
                    $judged[] = $m;
                }
            }
            $n = $next[$m] ?? null;
            $planned = $planned->plus($p['amount'] ?? 0);
            $sum = fn (string $k) => $unknown !== null || ($n[$k] ?? null) === null ? null : $text($known->plus($n[$k]));
            $out['months'][] = ['month' => $m, 'state' => $over ? 'over' : ($m . '-01' <= $t->asOf ? 'current' : 'ahead'), 'plan' => $text($p['amount'] ?? null), 'version' => $p['version'] ?? null, 'actual' => $text($actual),
                'difference' => $over && $p !== null && $actual !== null ? $text($actual->minus($p['amount'])) : null, 'expected' => $text($n['value'] ?? null), 'low' => $text($n['low'] ?? null), 'high' => $text($n['high'] ?? null),
                // والمجموعُ منذ أوّل السنة: منه يُرى الوصول
                'total' => ['plan' => $plan === [] ? null : $text($planned), 'actual' => $over && $unknown === null ? $text($known) : null, 'expected' => $sum('sum'), 'low' => $sum('sum_low'), 'high' => $sum('sum_high')]];
        }
        $better = Basis::moreIsBetter($t->basis);
        $whole = $plan === [] ? null : array_reduce($plan, fn (BigDecimal $c, array $p) => $c->plus($p['amount']), $zero);
        $out['plan'] = $text($whole);
        $out['forecast'] = $f === null ? null : ['state' => $f['state'], 'reason' => $f['reason'], 'method' => $f['method'], 'method_label' => $f['method'] === null ? null : Methods::label($f['method']), 'method_text' => $f['method'] === null ? null : Methods::ALL[$f['method']][1],
            'error' => $f['error'], 'tried' => array_map(fn (array $r) => ['month' => $r['month'], 'said' => $text($r['said']), 'was' => $text($r['was'])], array_slice(array_values(array_filter($f['trials'], fn (array $r) => $r['step'] === 1)), -6)),
            'turn' => $f['turn'] === null ? null : ['months' => $f['turn']['months'], 'off' => $text($f['turn']['off'])], 'lean' => $f['lean'], 'basis' => $f['method'] === null ? null : self::says($f, $h)];
        if ($f !== null) array_push($out['notes'], ...self::doubts($f, $h, $cur));
        if ($f !== null && $f['state'] === 'ok' && ($ram = Ramadan::note(array_keys($next))) !== null) $out['notes'][] = $ram;
        array_push($out['notes'], ...$h->notes);
        if ($plan !== []) array_push($out['notes'], ...self::within($plan, $months[0], $cur));

        // ١: حتى آخر شهرٍ مكتمل
        if ($judged !== [] && $unknown === null) {
            $diff = $done->minus($was);
            $pct = $was->isZero() ? null : $diff->multipliedBy(100)->dividedBy($was->abs(), 1, RoundingMode::HalfUp);
            $near = $pct === null ? $diff->isZero() : $pct->abs()->isLessThan(self::NEAR_PERCENT);
            $out['so_far'] = ['from' => $judged[0], 'to' => end($judged), 'actual' => $text($done), 'plan' => $text($was), 'difference' => $text($diff), 'pct' => $pct === null ? null : (string) $pct,
                'standing' => $near ? 'on' : ($diff->isPositive() === $better ? 'better' : 'worse')];
            [$out['parts'], $out['parts_reason']] = self::parts($t, $plan, $judged, $done, $was);
            $first = min(array_column($plan, 'approved_on'));
            if ($first > $judged[0] . '-' . History::daysIn($judged[0])) $out['notes'][] = "اعتُمدت الموازنةُ أوّلَ مرّةٍ يوم {$first}، فما قبله وُوزن بعد وقوعه.";
        } elseif ($unknown !== null) {
            $out['year_reason'] = "ما حصل في {$unknown} غيرُ معلوم، فلا مجموعَ للسنة";
        }

        // ٢: ما بقي من السنة، وإلى أين نصل. وما بقي من الجاري بعضُ شهرٍ لا شهر
        if ($whole !== null) $out['closed'] = self::closed($t, $b, $months, $whole);
        if ($unknown === null && $running && ! $h->known) {
            $out['year_reason'] = "ما حصل في {$h->next} حتى الآن غيرُ معلوم: ينقصه سعرُ صرف. فلا يُعرف ما بقي من السنة";
        } elseif ($whole !== null && $unknown === null) {
            $soFar = $known->plus($running ? $h->soFar() : $zero);
            $rest = $whole->minus($soFar);
            $n = count(array_filter($months, fn (string $m) => ! $t->isOver($m)));
            $gone = $running ? BigDecimal::of($h->day)->dividedBy(History::daysIn($h->next), 8, RoundingMode::HalfUp) : $zero;
            $out['left'] = ['amount' => $text($rest), 'months' => $n, 'days' => $n === 0 ? 0 : Settling::days(max((string) $t->asOf, CarbonImmutable::parse($months[0] . '-01', 'UTC')->subDay()->toDateString()), $end . '-' . History::daysIn($end)),
                'monthly' => $n === 0 || ! $rest->isPositive() ? null : $text($rest->dividedBy(BigDecimal::of($n)->minus($gone), 6, RoundingMode::HalfUp)), 'done' => $text($soFar)];
        }
        if ($unknown === null && ($last = $next[$end] ?? null) !== null) {
            $reach = fn (Levers $x) => self::yearEnd($t, $x, $known, $h->soFar(), $last, $whole, $better, $end) + ['tries' => $last['tries']];
            $out['year_end'] = $reach(Levers::none());
            // الربحُ من ثلاثة أرقام، وتوقعُه هنا من تاريخه وحدَه: لا يُقال كم تحرّكه المقابض
            if ($x !== null && ! $x->isZero() && $t->basis !== Basis::PROFIT) $out['trial'] = $reach($x);
        } elseif ($steps === 0 && $unknown === null) {
            $out['year_end'] = ['expected' => null, 'low' => null, 'high' => null, 'tries' => 0, 'reach' => $whole === null ? null : ($known->isEqualTo($whole) || $known->isGreaterThan($whole) === $better ? 'done' : 'missed'), 'difference' => $whole === null ? null : $text($known->minus($whole)), 'actual' => $text($known)];
        }

        return $out;
    }

    /**
     * نهايةُ السنة: ما عُلم، وما بقي من التوقع مضروباً في المقابض. فالتجربةُ الصفريّةُ هي الأصلُ نفسُه.
     *
     * @param  array<string, mixed>  $last  آخرُ شهرٍ في التوقع، بمجموعه حتى نهاية السنة
     * @return array<string, ?string>
     */
    private static function yearEnd(Track $t, Levers $x, BigDecimal $known, BigDecimal $soFar, array $last, ?BigDecimal $whole, bool $better, string $end): array
    {
        $times = in_array($t->basis, [Basis::SALES, Basis::INCOME], true) ? $x->onSales() : BigDecimal::one();
        $more = $t->basis === Basis::EXPENSE ? $x->expense->multipliedBy($x->monthly ? Settling::monthsUntil((string) $t->asOf, $end) : 1) : BigDecimal::zero();
        $at = fn (?BigDecimal $sum) => $sum === null ? null : $known->plus($soFar)->plus($sum->minus($soFar)->multipliedBy($times))->plus($more);
        [$v, $low, $high] = [$at($last['sum']), $at($last['sum_low']), $at($last['sum_high'])];
        $reach = match (true) {
            $whole === null => null,
            $low === null || $high === null => $v->isGreaterThanOrEqualTo($whole) === $better || $v->isEqualTo($whole) ? 'likely' : 'unlikely',
            ($better ? $low : $whole)->isGreaterThanOrEqualTo($better ? $whole : $high) => 'yes',
            ($better ? $whole : $low)->isGreaterThan($better ? $high : $whole) => 'no',
            default => 'maybe',
        };
        $text = fn (?BigDecimal $v) => $v === null ? null : BudgetPlan::text($v, (string) $t->currency);

        return ['expected' => $text($v), 'low' => $text($low), 'high' => $text($high), 'reach' => $reach, 'difference' => $whole === null ? null : $text($v->minus($whole))];
    }

    /** المغلقةُ تبقى تُقرأ، ويُقال من أغلقها ومتى. وإن زاد المصروفُ عليها فقبل إغلاقها أم بعده @param list<string> $months */
    private static function closed(Track $t, ?Budget $b, array $months, BigDecimal $whole): ?string
    {
        if (($c = BudgetPlan::closing($b)) === null) return null;
        $say = 'هذه الموازنةُ مغلقة' . match (true) {
            $c['on'] === null => '',
            $c['by'] === null => "، أُغلقت في {$c['on']}",
            default => "، أغلقها {$c['by']} في {$c['on']}",
        };
        if ($t->basis !== Basis::EXPENSE) return $say;
        $over = null;
        $run = BigDecimal::zero();
        foreach ($months as $m) {
            if ($m . '-01' > $t->asOf) break;
            if (($v = $t->actual($m)) === null) return $say;
            if (($run = $run->plus($v))->isGreaterThan($whole)) $over ??= $m;
        }
        $on = substr((string) $c['on'], 0, 7);

        return $say . match (true) {
            $over === null || ! $run->isGreaterThan($whole) => '',
            $on === '' => '، وما صُرف زاد عليها',
            $over < $on => '، وكان ما صُرف قد زاد عليها',
            $over === $on => '، وما صُرف زاد عليها في الشهر نفسِه',
            default => "، ثم زاد عليها ما صُرف في {$over}",
        };
    }

    /**
     * الفرقُ = أثرُ الكميّة + الباقي. لا يُفصل إلا متى وُوزنت القطعُ وعُدّت كلُّها بوحدة صنفها. والباقي متوسطُ السعر، ويتبدّل بالسعر وبمزيج
     * الأصناف معاً. فإن بيع مع القطع توصيلٌ أو خدمةٌ (`other`) فهو منهما معاً، ولا يُنسب إلى السعر: الموازنةُ لا تقول كم يُنتظر من التوصيل.
     *
     * @param  array<string, array{amount: BigDecimal, quantity: ?BigDecimal, version: int, approved_on: string, was: ?BigDecimal}>  $plan
     * @param  list<string>  $judged
     * @return array{0: ?array<string, ?string>, 1: ?string}
     */
    private static function parts(Track $t, array $plan, array $judged, BigDecimal $done, BigDecimal $was): array
    {
        if ($t->basis !== Basis::SALES) return [null, null];
        $planned = BigDecimal::zero();
        foreach ($judged as $m) {
            if ($plan[$m]['quantity'] === null) return [null, 'لم تُكتب القطعُ في الموازنة، فلا يُفصل أثرُ الكميّة عن أثر السعر'];
            $planned = $planned->plus($plan[$m]['quantity']);
        }
        if (! $planned->isPositive()) return [null, 'القطعُ في الموازنة صفر'];
        $u = $t->units($judged[0], (string) end($judged));
        if ($u['quantity'] === null) return [null, $u['reason']];
        $quantity = $u['quantity']->minus($planned)->multipliedBy($was)->dividedBy($planned, 6, RoundingMode::HalfUp);
        $quantity = Money::of($quantity, (string) $t->currency)->rounded()->amount;
        $rest = BudgetPlan::text($done->minus($was)->minus($quantity), (string) $t->currency);

        return [['quantity' => BudgetPlan::text($quantity, (string) $t->currency), 'rest' => $rest, 'price' => $u['other']->isZero() ? $rest : null, 'other' => BudgetPlan::text($u['other'], (string) $t->currency),
            'units' => (string) $u['quantity']->strippedOfTrailingZeros(), 'planned_units' => (string) $planned->strippedOfTrailingZeros()], null];
    }

    /**
     * ما يُقاس بغير ما يُظنّ: شهرٌ تبدّلت موازنتُه وقد مضى بعضُه، وسنةٌ لا تبدأ أوّلَ الشهر.
     *
     * @param  array<string, array{amount: BigDecimal, quantity: ?BigDecimal, version: int, approved_on: string, was: ?BigDecimal}>  $plan
     * @return list<string>
     */
    private static function within(array $plan, string $first, string $currency): array
    {
        $out = [];
        $start = Books::yearStart($first . '-' . History::daysIn($first));
        if (! str_ends_with($start, '-01')) $out[] = "السنةُ الماليّةُ تبدأ في {$start}، والموازنةُ بشهورٍ كاملة، فالمحسوبُ هنا من {$first}-01.";
        foreach ($plan as $month => $p) {
            if ($p['was'] === null || $p['was']->isEqualTo($p['amount']) || ! str_starts_with($p['approved_on'], $month) || str_ends_with($p['approved_on'], '-01')) continue;
            $out[] = "موازنةُ {$month} كانت " . Money::of($p['was'], $currency)->forHumans() . " حتى اعتُمدت النسخةُ {$p['version']} يوم {$p['approved_on']}. ويُقاس الشهرُ كلُّه بالجديدة.";
        }

        return $out;
    }

    /**
     * ما لا يعرفه المدى: تبدّلٌ لم يقع مثلُه، وخطأٌ في الجهة نفسِها شهراً بعد شهر.
     *
     * @param  array<string, mixed>  $f
     * @return list<string>
     */
    public static function doubts(array $f, History $h, string $currency): array
    {
        $out = [];
        if (($t = $f['turn']) !== null) {
            $out[] = 'ما حصل في ' . ($t['months'] === 1 ? $h->months[$h->count() - 1] : 'آخر ' . Counted::of($t['months'], 'month') . ' كاملة') . ($t['off']->isNegative() ? ' أقلُّ' : ' أكثرُ') . ' ممّا توقعناه بـ'
                . Money::of($t['off']->abs(), $currency)->forHumans() . ' ' . CurrencyCode::label($currency) . '، وهو أكبرُ من كلِّ خطأٍ اعتدناه. فمُدّ المدى إلى ما يكون إن بقي الحالُ عليه.';
        }
        if ($f['lean'] !== null) $out[] = self::leans($f['lean']) . '، فقد ' . ($f['lean']['more'] ? 'يزيد على أعلى المدى' : 'ينزل عن أدنى المدى') . '.';

        return $out;
    }

    /** @param array{months: int, more: bool} $lean */
    public static function leans(array $lean): string
    {
        return ($lean['more'] ? 'زاد ما حصل على ما توقعناه' : 'نقص ما حصل عمّا توقعناه') . ' في كلٍّ من آخر ' . Counted::of($lean['months'], 'month');
    }

    /** أساسُ الرقم المتوقَّع في جملة، تُكتب بجانبه أينما ظهر @param array<string, mixed> $f */
    public static function says(array $f, History $h): string
    {
        $e = $f['error'];

        return 'متوقَّعٌ بطريقة «' . Methods::label($f['method']) . '» من ' . Counted::of($h->count(), 'month') . ' كاملة'
            . ($e['ours'] === null ? '' : ". أخطأت هذه الطريقةُ في الماضي {$e['ours']}% في المتوسط، و«العام الماضي» {$e['last_year']}% على الشهور نفسِها" . ($e['better'] ? '' : '، فلم تسبقه'));
    }
}
