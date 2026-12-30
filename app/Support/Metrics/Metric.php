<?php

namespace App\Support\Metrics;

use App\Support\Money\Money;

/**
 * رقمٌ معلومٌ أو غيابُه بسببه — لا ثالثَ يُقرأ صفراً.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Analytics/Support/Metric.php (بلا التقدير والمدى)
 */
final readonly class Metric
{
    private function __construct(public ?Money $value, public ?string $reason, public ?string $detail)
    {
    }

    public static function ok(Money $value): self
    {
        return new self($value, null, null);
    }

    public static function unavailable(string $reason, ?string $detail = null): self
    {
        return new self(null, $reason, $detail);
    }

    public function isAvailable(): bool
    {
        return $this->value !== null;
    }

    public function why(): ?string
    {
        return $this->reason === null ? null : Unavailable::text($this->reason, $this->detail);
    }
}
