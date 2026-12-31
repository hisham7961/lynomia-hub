<?php

namespace App\Support\Fabric\Reconcile;

use App\Support\Fabric\Authority\Facts;
use App\Support\Fabric\Authority\Places;
use App\Support\Fabric\FactScope;
use App\Support\Fabric\Identity\Plain;
use App\Support\Fabric\Identity\Said;
use App\Support\Fabric\Identity\Told;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * دفعاتُ كلِّ بيع. ما تسمّيه الدفعةُ من مصدرها نفسِه أوّلاً، ثم ما يسمّيها الطلبُ به، ثم رقمُ الطلب عند مصدرها، ثم رقمُه عند
 * غيره: وهذا وحدَه لا يكفي إلا حيث العملةُ والمبلغُ والأيّامُ معه. وحيث يحمل الرقمَ طلبان فلمن يطابقه منهما وحدَه.
 *
 * والمتجرُ ومن يقبض له يذكران الدفعةَ نفسَها: يُسمع منهما واحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatFollows.php (`ofAnOrder`) وWhatDiffers.php (`heardOnce`)
 */
final class Payments
{
    private const DAYS_BEFORE = 10;

    private const DAYS_AFTER = 120;

    private const NEAR = 3;

    private const AT_ONCE = 1000;

    public const READS = ['id', 'connect_source_id', 'key', 'state', 'way', 'amount', 'captured', 'refunded', 'currency', 'fee', 'fee_tax', 'net', 'order_key', 'order_number', 'on_day', 'expected_on', 'payout_key', 'paid_currency', 'paid_amount'];

    public function __construct(private readonly Told $told, private readonly Places $places) {}

    /**
     * @param  list<Sale>  $sales
     * @return array<string, Paid> بمفتاح البيع، ولكلِّ بيعٍ واحد
     */
    public function of(string $company, array $sales): array
    {
        $its = array_fill(0, count($sales), []);
        foreach ($this->attached($company, $sales) as [$at, $charge]) $its[$at][] = $charge;
        [$heard, $behind] = [[], []];
        foreach ($its as $at => $charges) [$heard[$at], $behind[$at]] = $this->first($company, $charges);
        $refunds = $this->refunds($company, $sales, $heard);

        $paid = [];
        foreach ($sales as $at => $sale) $paid[$sale->ref()] = new Paid($heard[$at] ?? [], $behind[$at] ?? [], $refunds[$at] ?? []);

        return $paid;
    }

    /**
     * @param  list<Sale>  $sales
     * @return list<array{0: int, 1: stdClass}> رقمُ البيع في القائمة ودفعتُه
     */
    private function attached(string $company, array $sales): array
    {
        $keys = $numbers = $named = [];
        foreach ($sales as $at => $sale) foreach ($sale->orders as $order) {
            $keys[(string) $order->key][] = [$at, $order];
            if (($number = Plain::number($order->number)) !== null) $numbers[$number][] = [$at, $order];
            $refs = $order->refs === null ? [] : (array) json_decode((string) $order->refs, true);
            if (isset($refs['payment']) && is_scalar($refs['payment'])) $named[(string) $refs['payment']][] = $at;
        }
        $spelled = $numbers === [] ? [] : array_merge(...array_map(static fn (string|int $one): array => Plain::spellings((string) $one), array_keys($numbers)));
        $charges = [];
        foreach (['order_key' => [...array_keys($keys), ...$spelled], 'order_number' => $spelled, 'key' => array_keys($named)] as $field => $words) {
            foreach (array_chunk(array_values(array_unique(array_map('strval', $words))), self::AT_ONCE) as $some) {
                foreach ($this->charges($company)->whereIn("fabric_charges.{$field}", $some)->get() as $row) $charges[(int) $row->id] = $row;
            }
        }
        ksort($charges);

        $sure = $doubt = [];
        foreach ($charges as $charge) {
            $source = (string) $charge->connect_source_id;
            $number = Plain::number($charge->order_number ?? $charge->order_key);
            $byKey = $keys[(string) $charge->order_key] ?? [];
            $byNumber = $number === null ? [] : $numbers[$number] ?? [];
            $isIts = static fn (array $one): bool => (string) $one[1]->connect_source_id === $source;
            $tiers = [array_column(array_filter($byKey, $isIts), 0), $named[(string) $charge->key] ?? [], array_column(array_filter($byNumber, $isIts), 0)];
            $first = array_values(array_filter($tiers, static fn (array $some): bool => $some !== []))[0] ?? null;
            if ($first !== null && count($at = array_unique($first)) === 1) $sure[] = [reset($at), $charge];
            elseif ($byKey !== [] || $byNumber !== []) $doubt[] = [$charge, $number, [...$byKey, ...$byNumber]];
        }

        return [...$sure, ...$this->byNumber($company, $doubt)];
    }

    /**
     * رقمٌ أعطاه غيرُ من يذكر الدفعة: يُنظر أوّلاً أيحمله طلبٌ آخرُ في الشركة.
     *
     * @param  list<array{0: stdClass, 1: ?string, 2: list<array{0: int, 1: stdClass}>}>  $doubt
     * @return list<array{0: int, 1: stdClass}>
     */
    private function byNumber(string $company, array $doubt): array
    {
        if ($doubt === []) return [];
        $others = [];
        foreach ($this->told->ordersNumbered($company, array_values(array_unique(array_filter(array_map(static fn (array $one): ?string => $one[1], $doubt), static fn (?string $one): bool => $one !== null))), inBooks: false) as $one) $others[(string) $one->code][] = $one;

        $its = [];
        foreach ($doubt as [$charge, $number, $could]) {
            $mine = [];
            foreach ($could as [$at, $order]) $mine[$at][Sale::refOf($order)] = $order;
            $here = array_merge(...array_map(array_keys(...), array_values($mine)));
            $away = array_filter($others[(string) $number] ?? [], static fn (Said $one): bool => ! in_array($one->ref, $here, true));
            $amount = $charge->captured !== null && ! BigDecimal::of((string) $charge->captured)->isZero() ? (string) $charge->captured : (string) $charge->amount;
            $fits = static fn (string $total, string $currency, string $day): bool => $currency === $charge->currency && BigDecimal::of($total)->isEqualTo($amount) && abs(self::between($day, (string) $charge->on_day)) <= self::NEAR;
            if (count($mine) === 1 && $away === []) {
                $at = array_key_first($mine);
                $order = reset($mine[$at]);
                $days = self::between((string) $order->on_day, (string) $charge->on_day);
                $isNear = $days >= -self::DAYS_BEFORE && $days <= self::DAYS_AFTER;
                if ($isNear && $order->currency === $charge->currency && BigDecimal::of($amount)->isLessThanOrEqualTo((string) $order->total)) $its[] = [$at, $charge];

                continue;
            }
            $met = array_keys(array_filter($mine, static fn (array $orders): bool => array_filter($orders, static fn (stdClass $one): bool => $fits((string) $one->total, (string) $one->currency, (string) $one->on_day)) !== []));
            if (count($met) === 1 && array_filter($away, static fn (Said $one): bool => $fits((string) $one->amount, (string) $one->currency, (string) $one->day)) === []) $its[] = [$met[0], $charge];
        }

        return $its;
    }

    /**
     * @param  list<stdClass>  $charges
     * @return array{0: list<stdClass>, 1: list<stdClass>} من يُسمع أوّلاً، ومن بعده
     */
    private function first(string $company, array $charges): array
    {
        if ($charges === []) return [[], []];
        $places = array_map(fn (stdClass $one): int => $this->places->of($company, Facts::PAID, (string) $one->connect_source_id, substr((string) $one->on_day, 0, 10)), $charges);
        $first = min($places);

        return [array_values(array_filter($charges, static fn (int $at): bool => $places[$at] === $first, ARRAY_FILTER_USE_KEY)), array_values(array_filter($charges, static fn (int $at): bool => $places[$at] !== $first, ARRAY_FILTER_USE_KEY))];
    }

    /**
     * كلُّ مبلغٍ رُدّ مرّةً، سمّى الدفعةَ أو الطلب، ممّن يُسمع أوّلاً.
     *
     * @param  list<Sale>  $sales
     * @param  array<int, list<stdClass>>  $heard
     * @return array<int, list<stdClass>>
     */
    private function refunds(string $company, array $sales, array $heard): array
    {
        $of = ['charge_key' => [], 'order_key' => []];
        foreach ($heard as $at => $charges) foreach ($charges as $one) $of['charge_key']["{$one->connect_source_id}|{$one->key}"] = $at;
        foreach ($heard as $at => $charges) if ($charges !== []) foreach ($sales[$at]->orders as $order) $of['order_key']["{$order->connect_source_id}|{$order->key}"] = $at;
        $its = [];
        foreach ($of as $field => $by) foreach (array_chunk(array_values(array_unique(array_map(static fn (string $ref): string => explode('|', $ref, 2)[1], array_keys($by)))), self::AT_ONCE) as $some) {
            $rows = FactScope::forCompany('refunds', $company)->whereIn("fabric_refunds.{$field}", $some)->where('fabric_refunds.state', 'done')->orderBy('fabric_refunds.id')
                ->get(['fabric_refunds.id', 'fabric_refunds.connect_source_id', 'fabric_refunds.key', 'fabric_refunds.amount', 'fabric_refunds.currency', 'fabric_refunds.on_day', "fabric_refunds.{$field} as named"]);
            foreach ($rows as $row) if (($at = $by["{$row->connect_source_id}|{$row->named}"] ?? null) !== null) $its[$at][(int) $row->id] = $row;
        }

        return array_map(fn (array $rows): array => $this->first($company, array_values($rows))[0], $its);
    }

    private function charges(string $company): Builder
    {
        return FactScope::forCompany('charges', $company)->whereIn('fabric_charges.state', ['captured', 'partly_captured', 'authorised'])->select(array_map(static fn (string $one): string => "fabric_charges.{$one}", self::READS));
    }

    private static function between(string $day, string $later): int
    {
        return (int) CarbonImmutable::parse(substr($day, 0, 10))->diffInDays(CarbonImmutable::parse(substr($later, 0, 10)));
    }
}
