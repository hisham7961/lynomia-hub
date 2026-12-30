<?php

namespace App\Support\Metrics;

use App\Support\Money\Money;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * التغيّرُ بين رقمين، والحالاتُ التي تكذب فيها النسبةُ تُحجب بسببها:
 * أساسٌ صفريّ (نشاطٌ جديد)، وصفران (لا نشاط)، وأساسٌ سالب، ورقمٌ مجهول.
 *
 * الفرقُ يُحسب من الرقمين **بعد تقريبهما** لمنازل العملة: فما يُعرض يُطرح فيُساوي الفرقَ المعروض.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Intelligence/Delta.php
 */
final readonly class Delta
{
    private function __construct(public ?Money $absolute, public ?string $percent, public ?string $percentReason, public string $direction)
    {
    }

    public static function between(Metric $current, Metric $previous): self
    {
        if ($current->value === null || $previous->value === null) {
            return new self(null, null, $current->reason ?? $previous->reason, 'unknown');
        }
        $now = $current->value->rounded();
        $before = $previous->value->rounded();
        $diff = $now->minus($before);
        $direction = $diff->isZero() ? 'flat' : ($diff->amount->isNegative() ? 'down' : 'up');

        $reason = match (true) {
            $now->isZero() && $before->isZero() => Unavailable::NO_ACTIVITY,
            $before->isZero() => Unavailable::NEW_ACTIVITY,
            $before->amount->isNegative() => Unavailable::NEGATIVE_BASE,
            default => null,
        };

        return new self($diff, $reason === null ? self::percentOf($diff->amount, $before->amount, 2) : null, $reason, $direction);
    }

    /** نسبةٌ مئويّةٌ نصّاً، أو null لمقامٍ صفريّ */
    public static function percentOf(BigDecimal $part, BigDecimal $whole, int $scale): ?string
    {
        return $whole->isZero() ? null : (string) $part->multipliedBy(100)->dividedBy($whole, $scale, RoundingMode::HalfUp);
    }
}
