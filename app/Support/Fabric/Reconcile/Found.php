<?php

namespace App\Support\Fabric\Reconcile;

use Brick\Math\BigDecimal;

/**
 * طرفان وُضعا جنباً إلى جنب، لشيءٍ واحدٍ أو ليومٍ من مصدرٍ تنتظر حقائقُه الشيءَ نفسَه: ما كان يُنتظر، وما رُئي، وما يُعرف
 * من الطريق بينهما. وما معنى ذلك يقوله `Judgement`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Reconcile/WhatDiffers.php (كان جدولاً مؤقّتاً `cases_found`)
 */
final class Found
{
    /**
     * @param  string  $about  نوعُ الحقيقة: `orders` أو `payouts` أو `movements`
     * @param  string  $key  رقمُه عند مصدره، أو `day:` ويومُه
     * @param  ?BigDecimal  $observed  null = لم يُرَ شيء، وليس صفراً
     * @param  list<array{code: string, amount: BigDecimal}>  $parts  ما يُعرف أنه يفسّر الفرق
     * @param  array<string, mixed>  $evidence
     * @param  bool  $waits  ما ينقص قد يأتي بعد
     * @param  ?string  $dueOn  آخرُ يومٍ يأتي فيه عادةً. null = لا يُعرف
     * @param  ?string  $blind  لماذا لا يُحكم عليه أصلاً
     */
    public function __construct(
        public readonly string $about,
        public readonly string $source,
        public readonly string $key,
        public readonly string $currency,
        public readonly string $day,
        public readonly ?BigDecimal $expected,
        public readonly ?BigDecimal $observed,
        public readonly array $parts = [],
        public readonly array $evidence = [],
        public readonly int $counted = 1,
        public readonly bool $waits = false,
        public readonly ?string $dueOn = null,
        public readonly ?string $blind = null,
    ) {}

    /** حالةٌ واحدةٌ لكلٍّ منها (`reconciliation_cases_once`) */
    public function ref(): string
    {
        return "{$this->source}|{$this->about}|{$this->key}|{$this->currency}";
    }

    public function isEven(): bool
    {
        return $this->blind === null && ($this->expected ?? BigDecimal::zero())->isEqualTo($this->observed ?? BigDecimal::zero());
    }
}
