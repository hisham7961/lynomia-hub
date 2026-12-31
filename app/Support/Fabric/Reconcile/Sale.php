<?php

namespace App\Support\Fabric\Reconcile;

use App\Support\Fabric\Figures\Ordered;
use stdClass;

/**
 * **بيعٌ واحدٌ كيفما ذُكر**: ما قالته المتاجرُ عنه، وأمرُه في أودو، وأيُّ طلبٍ يُقارَن عنه. طلبٌ لم يُربط به شيءٌ بيعٌ وحدَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/SameSale.php
 */
final class Sale
{
    /**
     * @param  stdClass  $first  الطلبُ الذي يُقارَن عن البيع كلِّه (`Sales`)
     * @param  non-empty-list<stdClass>  $orders  طلباتُ المتاجر كلُّها، وهو منها
     * @param  list<stdClass>  $books  أوامرُه في أودو
     */
    public function __construct(public readonly ?int $thing, public readonly stdClass $first, public readonly array $orders, public readonly array $books = []) {}

    public static function refOf(stdClass $order): string
    {
        return "source:{$order->connect_source_id}|{$order->key}";
    }

    public function ref(): string
    {
        return self::refOf($this->first);
    }

    public function day(): string
    {
        return substr((string) $this->first->on_day, 0, 10);
    }

    /** ما أُلغي أو فشل لا يُنتظر له شيء */
    public function isSold(): bool
    {
        return ! in_array($this->first->state, Ordered::NOT_SOLD, true);
    }
}
