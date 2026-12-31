<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Contracts\Span;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Bound;
use App\Support\Fabric\Identity\Said;
use App\Support\Fabric\Identity\Transfers;
use App\Support\Money\CurrencyCode;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * ما حوّله مزوّدُ الدفع، وما قيّده البنكُ منه. الحركةُ المعلَّقةُ لم تصل بعد، والمعكوسةُ لم تبقَ. وحركةٌ من مزوّد دفعٍ لا
 * يُعرف لها تحويلٌ حالةٌ كذلك.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatDiffers.php (`payoutsAtTheBank`)
 */
final class PayoutAtBank extends OfPayouts
{
    /** @var array<string, Usual> */
    private array $usual = [];

    public function kind(): string
    {
        return ReconciliationCase::PAYOUT_BANK;
    }

    public function applies(string $company): bool
    {
        return HowFar::telling($company, HowFar::BANK) !== [] && HowFar::telling($company, 'payouts') !== [];
    }

    public function waitsFor(): string
    {
        return HowFar::BANK;
    }

    public function found(string $company, Span $days): array
    {
        $this->cleared = $found = [];
        foreach ($this->in($company, $days)->lazyById(self::PAGE, 'fabric_payouts.id', 'id')->chunk(self::PAGE) as $some) {
            $these = $some->values()->all();
            $had = Cases::had($company, $this->kind(), 'payouts', array_map(static fn (stdClass $one): array => [(string) $one->connect_source_id, (string) $one->key], $these));
            foreach ($this->together($company, $these) as $its) {
                $one = $this->compare($company, $its['payouts'], $its['movements'], $its['asked']);
                $was = $one === null ? null : $had["{$one->source}|{$one->key}"] ?? null;
                if ($one !== null && ($was !== null || ! $one->isEven()) && ($was === true || ! $this->isCleared($company, [HowFar::BANK], $one->day))) $found[] = $one;
            }
        }

        return [...$found, ...$this->unknown($company, $days)];
    }

    /**
     * أيٌّ من هذه التحويلات وصل كلُّه إلى البنك؟ وما نقص برسمٍ أخذه البنكُ أو قبله شخصٌ كما هو وصل كذلك. وبعضُ التحويل
     * ليس التحويل.
     *
     * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/AtTheBank.php (`hasAllOf`)
     *
     * @param  list<string>  $refs  `الأصل|المفتاح` (`Transfers`)
     * @return array<string, bool>
     */
    public function hasArrived(string $company, array $refs): array
    {
        [$of, $on] = Bound::to($company, 'transfer', $refs);
        [$payouts, $bank] = $this->beside($company, array_merge([], ...array_values($on)));
        $said = [];
        foreach ($refs as $ref) {
            $all = array_flip($on[$of[$ref] ?? 0] ?? []);
            $its = array_values(array_intersect_key($payouts, $all));
            [$expected, $observed, $fee, $blind] = $its === [] ? [BigDecimal::zero(), null, BigDecimal::zero(), null] : self::sums($its, array_values(array_intersect_key($bank, $all)));
            $said[$ref] = $blind === null && $observed !== null && (
                $expected->minus($observed)->minus($fee)->isZero() || $expected->minus($observed)->abs()->isLessThanOrEqualTo(BigDecimal::ofUnscaledValue(1, CurrencyCode::decimals((string) $its[0]->currency)))
                || DB::table('reconciliation_cases')->where('company_id', $company)->where('kind', $this->kind())->where('state', ReconciliationCase::ACCEPTED)->whereIn('connect_source_id', array_map(static fn (stdClass $one): string => (string) $one->connect_source_id, $its))
                    ->whereIn('about_key', array_map(static fn (stdClass $one): string => (string) $one->key, $its))->where('about', 'payouts')->where('observed', (string) $observed->toScale(6))->exists()
            );
        }

        return $said;
    }

    /**
     * @param  non-empty-list<stdClass>  $payouts  شيءٌ واحد، والأوّلُ من تُقال الحالةُ عنه
     * @param  list<stdClass>  $movements
     */
    private function compare(string $company, array $payouts, array $movements, int $asked): ?Found
    {
        $first = $payouts[0];
        [$expected, $observed, $fee, $blind] = self::sums($payouts, $movements);
        if ($observed === null && $blind === null && $expected->isZero()) return null;

        $isLess = ! $expected->isZero() && ($observed === null || $observed->abs()->isLessThan($expected->abs()));
        $usual = $this->usually($company, (string) $first->connect_source_id);
        $days = array_filter([...array_map(static fn (stdClass $one): ?string => self::day($one->arrived_on), $payouts), ...array_map(static fn (stdClass $one): ?string => self::day($one->expected_on), $payouts), $usual->due((string) self::day($first->on_day))]);

        return new Found('payouts', (string) $first->connect_source_id, (string) $first->key, (string) $first->currency, (string) self::day($first->on_day), $expected, $observed,
            match (true) {
                $first->state === 'held' && $observed === null => [['code' => 'reserve', 'amount' => $expected]],
                $observed !== null && $fee->isPositive() && $expected->minus($observed)->isEqualTo($fee) => [['code' => 'fee', 'amount' => $fee]],
                default => [],
            },
            array_filter(['said' => $first->state, 'payouts' => count($payouts) > 1 ? count($payouts) : 0, 'movements' => count(self::standsAs('booked', $movements)), 'pending' => count(self::standsAs('pending', $movements)),
                'reversed' => count(self::standsAs('reversed', $movements)), 'asked' => $asked, 'usual_days' => $usual->days()]),
            waits: $isLess, dueOn: $isLess && $days !== [] ? max($days) : null, blind: $blind);
    }

    /**
     * ما حُوّل، وما قيّده البنكُ منه (null = لا شيء)، وما أخذه منه، ولماذا لا يُقارَنان.
     *
     * @param  non-empty-list<stdClass>  $payouts
     * @param  list<stdClass>  $movements
     * @return array{0: BigDecimal, 1: ?BigDecimal, 2: BigDecimal, 3: ?string}
     */
    private static function sums(array $payouts, array $movements): array
    {
        $booked = self::standsAs('booked', $movements);
        $sum = static fn (array $some, string $field, bool $isPlain = false): BigDecimal => array_reduce($some, static function (BigDecimal $sum, stdClass $one) use ($field, $isPlain): BigDecimal {
            $its = BigDecimal::of((string) ($one->{$field} ?? '0'));

            return $sum->plus($isPlain ? $its->abs() : $its);
        }, BigDecimal::zero());
        $isOther = array_filter([...$payouts, ...$booked], static fn (stdClass $one): bool => $one->currency !== $payouts[0]->currency) !== [];

        return [$sum(array_filter($payouts, static fn (stdClass $one): bool => ! in_array($one->state, ['failed', 'cancelled'], true)), 'amount'), $booked === [] || $isOther ? null : $sum($booked, 'amount'), $sum($booked, 'fee', true), $isOther ? 'two_currencies' : null];
    }

    /** @param list<stdClass> $movements @return list<stdClass> */
    private static function standsAs(string $state, array $movements): array
    {
        return array_values(array_filter($movements, static fn (stdClass $one): bool => $one->stands === $state));
    }

    /**
     * كلُّ تحويلٍ مرّةً وما رُبط به، في يوم أوّل ما قيل عنه.
     *
     * @param  list<stdClass>  $rows
     * @return list<array{payouts: non-empty-list<stdClass>, movements: list<stdClass>, asked: int}>
     */
    private function together(string $company, array $rows): array
    {
        $refs = static fn (stdClass $one): string => "source:{$one->connect_source_id}|" . Transfers::PAYOUT . $one->key;
        $by = [];
        foreach ($rows as $row) $by[$refs($row)] = $row;
        [$of, $on] = Bound::to($company, 'transfer', array_keys($by));
        [$more, $bank] = $this->beside($company, array_values(array_diff(array_merge([], ...array_values($on)), array_keys($by))));
        $asked = Bound::asked($company, 'transfer', array_keys($by));
        $its = $done = [];
        foreach ($by as $ref => $row) {
            $thing = $of[$ref] ?? null;
            $all = $thing === null ? [$ref] : $on[$thing];
            if ($thing !== null && isset($done[$thing])) continue;
            if ($thing !== null) $done[$thing] = true;
            $payouts = array_values(array_intersect_key($by + $more, array_flip($all)));
            usort($payouts, static fn (stdClass $a, stdClass $b): int => [(string) $a->on_day, (int) $a->id] <=> [(string) $b->on_day, (int) $b->id]);
            // يُقال عنه في صفحة أوّله ويومه
            if ($payouts === [] || ! isset($by[$refs($payouts[0])])) continue;
            $its[] = ['payouts' => $payouts, 'movements' => array_values(array_intersect_key($bank, array_flip($all))), 'asked' => $asked[$ref] ?? 0];
        }

        return $its;
    }

    /** @param list<string> $refs @return array{0: array<string, stdClass>, 1: array<string, stdClass>} التحويلاتُ الأخرى، والحركاتُ بحالها */
    private function beside(string $company, array $refs): array
    {
        $by = ['payouts' => [], 'movements' => []];
        foreach ($refs as $ref) {
            [$origin, $key] = Said::parts($ref);
            [$set, $its] = Transfers::factOf($key);
            $by[$set][(string) Said::sourceOf($origin)][] = $its;
        }
        $payouts = $movements = [];
        foreach ($by['payouts'] as $source => $keys) foreach (array_chunk($keys, self::PAGE) as $some) {
            foreach ($this->payouts($company)->where('fabric_payouts.connect_source_id', $source)->whereIn('fabric_payouts.key', $some)->get() as $row) $payouts["source:{$source}|" . Transfers::PAYOUT . $row->key] = $row;
        }
        foreach ($by['movements'] as $source => $keys) foreach (array_chunk($keys, self::PAGE) as $some) {
            foreach (self::standing($company, $source, FactScope::forCompany('movements', $company)->where('fabric_movements.connect_source_id', $source)->whereIn('fabric_movements.key', $some)
                ->get(['fabric_movements.id', 'fabric_movements.key', 'fabric_movements.state', 'fabric_movements.booked_on', 'fabric_movements.amount', 'fabric_movements.currency', 'fabric_movements.fee', 'fabric_movements.on_day'])->all()) as $row) {
                $movements["source:{$source}|" . Transfers::MOVEMENT . $row->key] = $row;
            }
        }

        return [$payouts, $movements];
    }

    /** `stands`: مقيَّدةٌ أو معلَّقةٌ أو عكستها أخرى @param list<stdClass> $rows @return list<stdClass> */
    private static function standing(string $company, string $source, array $rows): array
    {
        $back = $rows === [] ? [] : DB::table('fabric_movements')->where('company_id', $company)->where('connect_source_id', $source)->whereIn('reverses_key', array_map(static fn (stdClass $one): string => (string) $one->key, $rows))
            ->where('state', 'booked')->whereNull('gone_at')->pluck('reverses_key')->flip()->all();
        foreach ($rows as $row) $row->stands = isset($back[$row->key]) ? 'reversed' : $row->state;

        return $rows;
    }

    /** ما وصل من مزوّد دفعٍ ولا يُعرف له تحويل @return list<Found> */
    private function unknown(string $company, Span $days): array
    {
        $rows = FactScope::forCompany('movements', $company)->where('fabric_movements.kind', 'payout')->where('fabric_movements.state', 'booked')->where('fabric_movements.amount', '>', 0)->whereNull('fabric_movements.reverses_key')
            ->where('fabric_movements.on_day', '>=', $days->from->toDateString())->where('fabric_movements.on_day', '<=', $days->to->toDateString())->orderBy('fabric_movements.id')
            ->get(['fabric_movements.id', 'fabric_movements.connect_source_id', 'fabric_movements.key', 'fabric_movements.state', 'fabric_movements.amount', 'fabric_movements.currency', 'fabric_movements.on_day']);
        $found = [];
        foreach ($rows->groupBy('connect_source_id') as $source => $its) foreach (array_chunk($its->all(), self::PAGE) as $some) {
            $had = Cases::had($company, $this->kind(), 'movements', array_map(static fn (stdClass $one): array => [(string) $source, (string) $one->key], $some));
            $refs = array_map(static fn (stdClass $one): string => "source:{$source}|" . Transfers::MOVEMENT . $one->key, $some);
            [$of] = Bound::to($company, 'transfer', $refs);
            $asked = Bound::asked($company, 'transfer', $refs);
            foreach (self::standing($company, (string) $source, $some) as $row) {
                $ref = "source:{$source}|" . Transfers::MOVEMENT . $row->key;
                if (isset($of[$ref]) || $row->stands !== 'booked') continue;
                // تحويلُها قد يكون ممّا أُزيل
                if (! ($had["{$source}|{$row->key}"] ?? false) && $this->isCleared($company, ['payouts'], (string) $row->on_day, self::BEFORE)) continue;
                $found[] = new Found('movements', (string) $source, (string) $row->key, (string) $row->currency, (string) self::day($row->on_day), null, BigDecimal::of((string) $row->amount),
                    evidence: array_filter(['said' => $row->state, 'asked' => $asked[$ref] ?? 0]), blind: 'no_payout_is_known');
            }
        }

        return $found;
    }

    /** كم يأخذ المالُ من هذا المزوّد حتى يصل */
    private function usually(string $company, string $source): Usual
    {
        return $this->usual["{$company} {$source}"] ??= new Usual(array_values(array_filter(array_map(static function (array $its): array {
            $days = array_map(static fn (stdClass $one): string => (string) self::day($one->booked_on), array_filter($its['movements'], static fn (stdClass $one): bool => $one->stands === 'booked'));

            return [(string) self::day($its['payouts'][0]->on_day), $days === [] ? null : min($days)];
        }, $this->together($company, $this->payouts($company)->where('fabric_payouts.connect_source_id', $source)->where('fabric_payouts.on_day', '>=', Usual::since())->whereNotIn('fabric_payouts.state', ['failed', 'cancelled'])
            ->orderByDesc('fabric_payouts.on_day')->orderByDesc('fabric_payouts.id')->limit(Usual::SAMPLE)->get()->all())), fn (array $pair): bool => $pair[1] !== null || ! $this->isCleared($company, [HowFar::BANK], $pair[0]))));
    }
}
