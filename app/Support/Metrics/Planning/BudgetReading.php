<?php

namespace App\Support\Metrics\Planning;

use App\Models\Budget;
use App\Models\User;
use App\Support\Money\CurrencyCode;
use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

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
    public static function for(?User $u, Track $t, ?Budget $b, string $year, bool $ahead = true): array
    {
        $why = BudgetPlan::denied($u);

        return self::of($t, $why === null ? $b : null, $year, $ahead, $why);
    }

    /** @return array<string, mixed> */
    public static function of(Track $t, ?Budget $b, string $year, bool $ahead = true, ?string $hidden = null): array
    {
        $plan = $hidden === null ? BudgetPlan::inForce($b) : [];
        $months = BudgetPlan::months($year);
        $end = end($months);
        $out = ['state' => $t->state, 'reason' => $t->reason, 'basis' => $t->basis, 'label' => Basis::label($t->basis), 'definition' => Basis::ALL[$t->basis][1], 'company_id' => $t->companyId, 'currency' => $t->currency, 'year' => $year, 'as_of' => $t->asOf,
            'complete_through' => $t->through, 'notes' => $t->notes, 'budget' => $plan !== [], 'budget_reason' => $hidden, 'budget_id' => $hidden === null ? $b?->id : null, 'plan' => null, 'so_far' => null, 'left' => null, 'year_end' => null, 'year_reason' => null, 'parts' => null, 'parts_reason' => null,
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
        $steps = $h->next > $end ? 0 : count(array_filter($months, fn (string $m) => $m >= $h->next));
        $f = $steps === 0 || ! $ahead ? null : $t->forecast($steps);
        $next = [];
        foreach ($f['months'] ?? [] as $x) $next[$x['month']] = $x;

        $zero = BigDecimal::zero();
        $done = $was = $known = $zero;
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
            $x = $next[$m] ?? null;
            $out['months'][] = ['month' => $m, 'state' => $over ? 'over' : ($actual !== null ? 'current' : 'ahead'), 'plan' => $text($p['amount'] ?? null), 'version' => $p['version'] ?? null, 'actual' => $text($actual),
                'difference' => $over && $p !== null && $actual !== null ? $text($actual->minus($p['amount'])) : null, 'expected' => $text($x['value'] ?? null), 'low' => $text($x['low'] ?? null), 'high' => $text($x['high'] ?? null)];
        }
        $better = Basis::moreIsBetter($t->basis);
        $whole = $plan === [] ? null : array_reduce($plan, fn (BigDecimal $c, array $p) => $c->plus($p['amount']), $zero);
        $out['plan'] = $text($whole);
        $out['forecast'] = $f === null ? null : ['state' => $f['state'], 'reason' => $f['reason'], 'method' => $f['method'], 'method_label' => $f['method'] === null ? null : Methods::label($f['method']), 'method_text' => $f['method'] === null ? null : Methods::ALL[$f['method']][1],
            'error' => $f['error'], 'basis' => $f['method'] === null ? null : self::says($f, $h)];
        if ($f !== null && $f['state'] === 'ok' && ($ram = Ramadan::note(array_keys($next))) !== null) $out['notes'][] = $ram;
        array_push($out['notes'], ...$h->notes);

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

        // ٢: ما بقي من السنة، وإلى أين نصل
        $soFar = $known->plus($steps > 0 ? $h->soFar() : $zero);
        if ($whole !== null && $unknown === null) {
            $rest = $whole->minus($soFar);
            $n = count(array_filter($months, fn (string $m) => ! $t->isOver($m)));
            $out['left'] = ['amount' => $text($rest), 'months' => $n, 'monthly' => $n === 0 || ! $rest->isPositive() ? null : $text($rest->dividedBy($n, 6, RoundingMode::HalfUp)), 'done' => $text($soFar)];
        }
        if ($unknown === null && ($last = $next[$end] ?? null) !== null) {
            [$v, $low, $high] = [$known->plus($last['sum']), $last['sum_low'] === null ? null : $known->plus($last['sum_low']), $last['sum_high'] === null ? null : $known->plus($last['sum_high'])];
            $reach = null;
            if ($whole !== null) {
                $reach = match (true) {
                    $low === null || $high === null => $v->isGreaterThanOrEqualTo($whole) === $better || $v->isEqualTo($whole) ? 'likely' : 'unlikely',
                    ($better ? $low : $whole)->isGreaterThanOrEqualTo($better ? $whole : $high) => 'yes',
                    ($better ? $whole : $low)->isGreaterThan($better ? $high : $whole) => 'no',
                    default => 'maybe',
                };
            }
            $out['year_end'] = ['expected' => $text($v), 'low' => $text($low), 'high' => $text($high), 'tries' => $last['tries'], 'reach' => $reach, 'difference' => $whole === null ? null : $text($v->minus($whole))];
        } elseif ($steps === 0 && $unknown === null) {
            $out['year_end'] = ['expected' => null, 'low' => null, 'high' => null, 'tries' => 0, 'reach' => $whole === null ? null : ($known->isEqualTo($whole) || $known->isGreaterThan($whole) === $better ? 'done' : 'missed'), 'difference' => $whole === null ? null : $text($known->minus($whole)), 'actual' => $text($known)];
        }

        return $out;
    }

    /**
     * الفرقُ = أثرُ الكميّة + أثرُ متوسط السعر، بلا باقٍ. لا يُفصل إلا متى وُوزنت القطعُ وعُدّت كلُّها بوحدة صنفها. ومتوسطُ السعر يتبدّل
     * بالسعر وبمزيج الأصناف معاً، فلا يُسمّى سعراً وحدَه.
     *
     * @param  array<string, array{amount: BigDecimal, quantity: ?BigDecimal, version: int, approved_on: string}>  $plan
     * @param  list<string>  $judged
     * @return array{0: ?array<string, string>, 1: ?string}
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

        return [['quantity' => BudgetPlan::text($quantity, (string) $t->currency), 'price' => BudgetPlan::text($done->minus($was)->minus($quantity), (string) $t->currency),
            'units' => (string) $u['quantity']->strippedOfTrailingZeros(), 'planned_units' => (string) $planned->strippedOfTrailingZeros()], null];
    }

    /** أساسُ الرقم المتوقَّع في جملة، تُكتب بجانبه أينما ظهر @param array<string, mixed> $f */
    public static function says(array $f, History $h): string
    {
        $e = $f['error'];

        return 'متوقَّعٌ بطريقة «' . Methods::label($f['method']) . '» من ' . \App\Support\Platform\Counted::of($h->count(), 'month') . ' كاملة'
            . ($e['ours'] === null ? '' : ". أخطأت هذه الطريقةُ في الماضي {$e['ours']}% في المتوسط، و«العام الماضي» {$e['last_year']}% على الشهور نفسِها" . ($e['better'] ? '' : '، فلم تسبقه'));
    }
}
