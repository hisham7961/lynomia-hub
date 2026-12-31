<?php

namespace App\Support\Fabric\Reconcile;

use App\Models\Fabric\ReconciliationCase;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;

/**
 * ما على العميل، وما قُبض منه. ما أُلغي لا يُنتظر له شيء: ما قُبض عنه ولم يُردّ فرق.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatDiffers.php (`ordersAndTheirMoney`)
 */
final class OrderAndPayment extends OfOrders
{
    /** ما يمرّ بمزوّد دفع. النقدُ عند الباب والحوالةُ لا يذكرهما أحدٌ دفعةً */
    private const ONLINE = ['card', 'wallet', 'later'];

    public function __construct(Sales $sales, private readonly Payments $payments)
    {
        parent::__construct($sales);
    }

    public function kind(): string
    {
        return ReconciliationCase::ORDER_PAYMENT;
    }

    public function applies(string $company): bool
    {
        return HowFar::telling($company, 'orders') !== [] && HowFar::telling($company, 'charges') !== [];
    }

    public function waitsFor(): string
    {
        return HowFar::PAYMENTS;
    }

    protected function others(string $company, array $sales): array
    {
        return array_filter($this->payments->of($company, $sales), static fn (Paid $one): bool => $one->heard !== []);
    }

    protected function compare(string $company, Sale $sale, Paid|bool|null $other): ?Found
    {
        $order = $sale->first;
        $paid = $other instanceof Paid ? $other : new Paid;
        $currency = (string) $order->currency;
        $back = $paid->givenBack($currency);
        $blind = $paid->blind($currency);
        $captured = $blind === null ? $paid->captured($currency) : null;
        // ما أُلغي: ما بقي عندنا منه بعد الردّ
        if (! $sale->isSold() && $captured !== null) $captured = $captured->isGreaterThan($back) ? $captured->minus($back) : null;
        $expected = self::total($sale);
        if ($blind === null && $expected->isZero() && $captured === null) return null;

        $isLess = ($captured ?? BigDecimal::zero())->isLessThan($expected);
        if ($blind === null && $isLess && $paid->isMoreBehind($currency)) $blind = 'one_side_says_too_little';
        $isWaiting = $isLess && ($captured === null || $order->payment_state === 'partly_paid');

        return new Found('orders', (string) $order->connect_source_id, (string) $order->key, $currency, $sale->day(), $expected, $captured,
            // أُنقص الطلبُ بقدر ما رُدّ منه
            $sale->isSold() && $captured !== null && $captured->isGreaterThan($expected) && $back->isPositive() ? [['code' => 'given_back', 'amount' => $back->negated()]] : [],
            array_filter(['said' => $order->state, 'payments' => count($paid->heard), 'authorised' => $paid->authorised(), 'given_back' => $back->isZero() ? null : (string) $back->toScale(6), 'behind' => count($paid->behind)]),
            waits: $isWaiting, dueOn: $isWaiting ? $this->usually($company, (string) $order->connect_source_id)->due($sale->day()) : null, blind: $blind);
    }

    /** دفعةٌ ذهبت لا يُقال إنها لم تكن. وما رُدّ لا يُحتاج إلا حيث قُبض أكثرُ ممّا يستحق */
    protected function isLost(string $company, Sale $sale, ?Found $one): bool
    {
        return $this->isCleared($company, [HowFar::PAYMENTS], $sale->day())
            || ($one !== null && ($one->observed ?? BigDecimal::zero())->isGreaterThan($one->expected ?? BigDecimal::zero()) && $this->isCleared($company, ['refunds'], $sale->day()));
    }

    protected function isMissed(Sale $sale): bool
    {
        return $sale->first->payment_state === 'paid' && in_array($sale->first->pay_way, self::ONLINE, true);
    }

    protected function pairs(string $company, string $source): array
    {
        $sales = $this->sales->sample($company, $source, static fn (Builder $q) => $q->where('fabric_orders.payment_state', 'paid')->whereIn('fabric_orders.pay_way', self::ONLINE));
        $paid = $this->payments->of($company, $sales);

        return array_map(static fn (Sale $sale): array => [$sale->day(), $paid[$sale->ref()]->day()], $sales);
    }
}
