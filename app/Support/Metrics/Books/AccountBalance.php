<?php

namespace App\Support\Metrics\Books;

use Brick\Math\BigDecimal;

/** حسابٌ واحدٌ في دفتر شركةِ مصدرٍ واحدة: ما رُحّل إليه قبل الفترة، وما تحرّك فيها. كلُّه مدينٌ ناقص دائن. */
final readonly class AccountBalance
{
    public function __construct(
        public string $key,         // شركةُ المصدر:رقمُ الحساب — الرقمُ وحدَه يتكرّر بين الحسابات والشركات
        public string $source,
        public ?string $code,
        public string $name,
        public ?string $kind,
        public BigDecimal $opening,
        public BigDecimal $debit,
        public BigDecimal $credit,
    ) {
    }

    public function movement(): BigDecimal
    {
        return $this->debit->minus($this->credit);
    }

    public function closing(): BigDecimal
    {
        return $this->opening->plus($this->movement());
    }

    public function isEmpty(): bool
    {
        return $this->opening->isZero() && $this->debit->isZero() && $this->credit->isZero();
    }
}
