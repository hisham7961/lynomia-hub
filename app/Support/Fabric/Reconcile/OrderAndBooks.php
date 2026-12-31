<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use App\Support\Fabric\Identity\Bound;
use App\Support\Fabric\Identity\Told;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use stdClass;

/**
 * بكم بيع في المتجر، وبكم هو في أودو. عرضُ السعر ليس بيعاً بعد: يُنتظر. وأمرٌ أُلغي في أودو وطلبُه قائمٌ لا يتّفقان.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatDiffers.php (`ordersAndTheirInvoices`، وكان الطرفُ
 * الآخرُ الفاتورة: المرآةُ لا تربط فاتورةً بأمرها)
 */
final class OrderAndBooks extends OfOrders
{
    public const BOOKED = ['sale', 'done'];

    public function __construct(Sales $sales, private readonly Told $told)
    {
        parent::__construct($sales);
    }

    public function kind(): string
    {
        return ReconciliationCase::ORDER_BOOKS;
    }

    public function applies(string $company): bool
    {
        return $this->told->hasBooks($company) && HowFar::telling($company, 'orders') !== [];
    }

    public function waitsFor(): string
    {
        return HowFar::BOOKS;
    }

    protected function others(string $company, array $sales): array
    {
        $its = [];
        foreach ($sales as $sale) if ($sale->books !== []) $its[$sale->ref()] = true;

        return $its;
    }

    protected function compare(string $company, Sale $sale, Paid|bool|null $other): ?Found
    {
        if ($sale->books === [] && ! $sale->isSold()) return null;
        $order = $sale->first;
        $booked = array_values(array_filter($sale->books, static fn (stdClass $one): bool => in_array($one->state, self::BOOKED, true)));
        $quotes = count(array_filter($sale->books, static fn (stdClass $one): bool => in_array($one->state, ['draft', 'sent'], true)));
        $blind = null;
        foreach ($booked as $one) $blind ??= $one->amount_total === null ? 'one_side_says_too_little' : ($one->currency_code !== $order->currency ? 'two_currencies' : null);
        $observed = match (true) {
            $blind !== null => null,
            $booked !== [] => BigDecimal::sum(...array_map(static fn (stdClass $one): BigDecimal => BigDecimal::of((string) $one->amount_total), $booked)),
            default => $sale->books === [] || $quotes > 0 ? null : BigDecimal::zero(),
        };
        $expected = self::total($sale);
        $usual = $this->usually($company, (string) $order->connect_source_id);
        $isWaiting = $observed === null || ($quotes > 0 && $observed->isLessThan($expected));

        return new Found('orders', (string) $order->connect_source_id, (string) $order->key, (string) $order->currency, $sale->day(), $expected, $observed,
            evidence: array_filter(['said' => $order->state, 'orders' => count($booked), 'quotes' => $quotes, 'cancelled' => count($sale->books) - count($booked) - $quotes, 'like' => self::like($order, $expected, $observed)]),
            waits: $isWaiting, dueOn: $isWaiting ? $usual->due($sale->day()) : null, blind: $blind);
    }

    protected function isMissed(Sale $sale): bool
    {
        return in_array($sale->first->state, Sales::STANDS, true);
    }

    protected function asked(string $company, array $missed): array
    {
        return Bound::asked($company, 'order', array_map(static fn (Sale $one): string => $one->ref(), $missed));
    }

    protected function pairs(string $company, string $source): array
    {
        $sales = $this->sales->sample($company, $source, static fn (Builder $q) => $q->whereIn('fabric_orders.state', Sales::STANDS));

        return array_map(static function (Sale $sale): array {
            $days = array_filter(array_map(static fn (stdClass $one): ?string => $one->order_day === null ? null : substr((string) $one->order_day, 0, 10), $sale->books), static fn (?string $day): bool => $day !== null);

            return [$sale->day(), $days === [] ? null : min($days)];
        }, $sales);
    }

    /** أيساوي الفرقُ جزءاً من الطلب بعينه؟ يدلّ القارئَ، ولا يفسّر الفرقَ وحدَه */
    private static function like(stdClass $order, BigDecimal $expected, ?BigDecimal $observed): ?string
    {
        if ($observed === null || ($difference = $expected->minus($observed)->abs())->isZero()) return null;
        foreach (['shipping', 'tax', 'reduction', 'other_charges'] as $part) if ($order->{$part} !== null && BigDecimal::of((string) $order->{$part})->abs()->isEqualTo($difference)) return $part;

        return null;
    }
}
