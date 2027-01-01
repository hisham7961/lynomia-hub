<?php

namespace App\Support\Law\Tax;

use App\Models\EntityTaxRecord;
use Brick\Math\BigDecimal;

/**
 * قولٌ في ضريبةٍ عن فترة: نوعُه ومبلغُه ويومُه ومن أين جاء.
 *
 * **الوصلةُ لمحرّك القواعد القانونية:** `TaxStanding` لا يعرف من أين جاءت الأقوال. اليومَ كلُّها ممّا كتبه الناس (`of`)، والمحرّكُ
 * حين يأتي يبني من نوعه هو أقوالاً يعرضها `TaxStanding::of` بجانب هذه، ولا يحلّ أحدُهما محلَّ الآخر.
 */
final class Claim
{
    public const DUE = 'due';

    public const FILED = 'filed';

    public const PAID = 'paid';

    public const REFUNDED = 'refunded';

    public const PROVISIONED = 'provisioned';

    /** ما يتكرّر في الفترة الواحدة، وما عداه واحدٌ لها */
    public const MANY = [self::PAID, self::REFUNDED];

    /** النوعُ ⇒ [اسمُه، ما يومُه] */
    public const KINDS = [
        self::DUE => ['مستحقّ', 'آخرُ موعدٍ للدفع'],
        self::FILED => ['إقرارٌ قُدِّم', 'يومُ التقديم'],
        self::PAID => ['دفعة', 'يومُ الدفع'],
        self::REFUNDED => ['استردادٌ قُبض', 'يومُ القبض'],
        self::PROVISIONED => ['مخصَّص', 'يومُ التخصيص'],
    ];

    public function __construct(public readonly string $kind, public readonly string $from, public readonly string $to, public readonly string $on, public readonly ?BigDecimal $amount, public readonly string $source)
    {
        if (! isset(self::KINDS[$kind])) throw new \InvalidArgumentException($kind);
        if ($amount === null && $kind !== self::FILED) throw new \InvalidArgumentException('الإقرارُ وحدَه يُكتب بلا مبلغ');
    }

    public static function of(EntityTaxRecord $r): self
    {
        return new self($r->kind, substr($r->from_day, 0, 10), substr($r->to_day, 0, 10), substr($r->on_day, 0, 10), $r->amount === null ? null : BigDecimal::of($r->amount), $r->source);
    }
}
