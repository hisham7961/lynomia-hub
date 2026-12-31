<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\FactScope;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * البيعُ وطرفُه الآخر. ما وُجد طرفُه يُقارَن وحدَه، وما لم يوجد يُجمع مع أمثاله في يومه من مصدره حالةً واحدة، وحيث يوجد
 * الطرفُ عادةً لا غير. وما كانت له حالةٌ وحدَه يبقى وحدَه.
 */
abstract class OfOrders implements Compares
{
    use AsksWhatWasCleared;

    /** @var array<string, true> أيّامُ مصادرَ وُجد فيها الطرفُ الآخر لبيع */
    private array $met = [];

    /** @var array<string, true> أيّامُ مصادرَ فيها بيعٌ ينتظر جوابَ شخص */
    private array $aside = [];

    /** @var array<string, Usual> */
    private array $usual = [];

    public function __construct(protected readonly Sales $sales) {}

    /**
     * الطرفُ الآخرُ لكلِّ بيعٍ وُجد له.
     *
     * @param  list<Sale>  $sales
     * @return array<string, Paid|true>
     */
    abstract protected function others(string $company, array $sales): array;

    /** @param Paid|true|null $other null: كان له فذهب. والناتجُ null = لا شيءَ يُقارَن */
    abstract protected function compare(string $company, Sale $sale, Paid|bool|null $other): ?Found;

    /** أيُفتقد الطرفُ الآخرُ لهذا البيع؟ */
    abstract protected function isMissed(Sale $sale): bool;

    /** @return list<array{0: string, 1: ?string}> من آخر أيّام هذا المصدر (`Usual`) */
    abstract protected function pairs(string $company, string $source): array;

    /**
     * ما قد يكون طرفُه هنا وينتظر جوابَ شخص: لا يُقال إنه ناقص. كم سؤالاً عن كلٍّ منها.
     *
     * @param  list<Sale>  $missed
     * @return array<string, int>
     */
    protected function asked(string $company, array $missed): array
    {
        return [];
    }

    /** أذهب بمدّة الحفظ ما قد يكون طرفَ هذا البيع أو بعضَه؟ @param ?Found $one ما خرج من المقارنة، وnull حيث لا طرف */
    protected function isLost(string $company, Sale $sale, ?Found $one): bool
    {
        return false;
    }

    public function found(string $company, Span $days): array
    {
        $this->cleared = [];
        $open = Cases::ofDays($company, $this->kind(), $days);
        $this->met = $this->aside = $found = $waiting = $asked = [];
        foreach ($this->sales->on($company, $days) as $some) {
            [$told, $missed, $aside] = $this->sorted($company, $some, $open);
            array_push($found, ...$told);
            foreach ($aside as $sale) {
                $this->aside["{$sale->first->connect_source_id}|{$sale->day()}"] = true;
                $asked[$at = "{$sale->first->connect_source_id}|{$sale->day()}|{$sale->first->currency}"] = ($asked[$at] ?? 0) + 1;
            }
            foreach ($missed as $sale) {
                $at = "{$sale->first->connect_source_id}|{$sale->day()}|{$sale->first->currency}";
                $waiting[$at] = [($waiting[$at][0] ?? BigDecimal::zero())->plus((string) $sale->first->total), ($waiting[$at][1] ?? 0) + 1];
            }
        }
        foreach ($waiting as $at => [$sum, $many]) {
            [$source, $day, $currency] = explode('|', $at);
            $usual = $this->usually($company, $source);
            if (! isset($open[$at]) && ! $usual->isExpected()) continue;
            $found[] = new Found('orders', $source, ReconciliationCase::OF_A_DAY . $day, $currency, $day, $sum, null, evidence: array_filter(['usual_days' => $usual->days(), 'asked' => $asked[$at] ?? null], static fn (?int $one): bool => $one !== null),
                counted: $many, waits: true, dueOn: $usual->due($day));
        }

        return $found;
    }

    public function over(string $company, Span $days, array $cases): array
    {
        $said = $by = [];
        foreach ($cases as $case) {
            $at = $case->isOfADay() ? "{$case->connect_source_id}|" . substr($case->about_key, strlen(ReconciliationCase::OF_A_DAY)) : null;
            // وما بقي منه سؤالٌ لم يتّفق بعد
            if ($at !== null) $said[$case->id] = isset($this->met[$at]) && ! isset($this->aside[$at]) ? 'agreed' : 'gone';
            else $by[$case->connect_source_id][$case->about_key][] = $case->id;
        }
        foreach ($by as $source => $keys) foreach (array_chunk(array_map('strval', array_keys($keys)), 500) as $some) {
            $on = FactScope::forCompany('orders', $company)->where('fabric_orders.connect_source_id', $source)->whereIn('fabric_orders.key', $some)->pluck('fabric_orders.on_day', 'fabric_orders.key');
            foreach ($some as $key) foreach ($keys[$key] as $id) {
                $day = $on->has($key) ? substr((string) $on[$key], 0, 10) : null;
                $said[$id] = $day === null || ($day >= $days->from->toDateString() && $day <= $days->to->toDateString()) ? 'gone' : $day;
            }
        }

        return $said;
    }

    public function waiting(string $company, string $source, string $day, string $currency): array
    {
        $its = [];
        $open = Cases::ofDays($company, $this->kind(), $on = new Span(CarbonImmutable::parse($day), CarbonImmutable::parse($day)));
        foreach ($this->sales->on($company, $on, $source) as $some) {
            foreach ($this->sorted($company, $some, $open)[1] as $sale) if ($sale->first->currency === $currency) $its[] = $sale;
        }

        return $its;
    }

    /**
     * @param  list<Sale>  $sales
     * @param  array<string, true>  $open  أيّامٌ حالتُها لم تُغلق: طرفا ما فيها هنا
     * @return array{0: list<Found>, 1: list<Sale>, 2: list<Sale>} ما يُقارَن وحدَه، وما ينتظر طرفَه، وما ينتظر جوابَ شخص
     */
    private function sorted(string $company, array $sales, array $open): array
    {
        $others = $this->others($company, $sales);
        $had = Cases::had($company, $this->kind(), 'orders', array_map(static fn (Sale $one): array => [(string) $one->first->connect_source_id, (string) $one->first->key], $sales));
        $found = $missed = [];
        foreach ($sales as $sale) {
            $other = $others[$sale->ref()] ?? null;
            $isOwn = isset($had["{$sale->first->connect_source_id}|{$sale->first->key}"]);
            $isHeld = ($had["{$sale->first->connect_source_id}|{$sale->first->key}"] ?? false) || isset($open["{$sale->first->connect_source_id}|{$sale->day()}|{$sale->first->currency}"]);
            if ($other !== null) $this->met["{$sale->first->connect_source_id}|{$sale->day()}"] = true;
            if ($other !== null || $isOwn) {
                $one = $this->compare($company, $sale, $other);
                if ($one !== null && ($isOwn || ! $one->isEven()) && ($isHeld || ! $this->isLost($company, $sale, $other === null ? null : $one))) $found[] = $one;
            } elseif (($isHeld || ! $this->isLost($company, $sale, null)) && $sale->isSold() && BigDecimal::of((string) $sale->first->total)->isPositive() && $this->isMissed($sale)) {
                $missed[] = $sale;
            }
        }

        $asked = $missed === [] ? [] : $this->asked($company, $missed);

        return [$found, array_values(array_filter($missed, static fn (Sale $one): bool => ($asked[$one->ref()] ?? 0) === 0)), array_values(array_filter($missed, static fn (Sale $one): bool => ($asked[$one->ref()] ?? 0) > 0))];
    }

    protected function usually(string $company, string $source): Usual
    {
        return $this->usual["{$company} {$source}"] ??= new Usual(array_values(array_filter($this->pairs($company, $source), fn (array $pair): bool => $pair[1] !== null || ! $this->isCleared($company, $this->waitsFor() === HowFar::BOOKS ? [] : [$this->waitsFor()], $pair[0]))));
    }

    protected static function total(Sale $sale): BigDecimal
    {
        return $sale->isSold() ? BigDecimal::of((string) $sale->first->total) : BigDecimal::zero();
    }
}
