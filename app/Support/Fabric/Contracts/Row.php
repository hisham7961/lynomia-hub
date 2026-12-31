<?php

namespace App\Support\Fabric\Contracts;

use Carbon\CarbonImmutable;

/**
 * شيءٌ واحدٌ كما قاله مصدر، بحقول نوعه. حقلٌ لم يقله المصدرُ لا يوجد هنا، وحقلٌ قاله فارغاً يوجد وقيمتُه null.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/Row.php
 */
final class Row
{
    /**
     * @param  string  $key  رقمُه عند المصدر
     * @param  ?CarbonImmutable  $seenAt  اللحظةُ التي يعطيها المصدرُ لهذه الحالة، إن أعطاها
     * @param  array<string, mixed>  $values  بالحقل
     * @param  array<string, list<array<string, mixed>>>  $children  بالنوع التابع، ولكلِّ صفٍّ `key`
     * @param  ?int  $workedOutFrom  السجلُّ الذي أُعيدت قراءتُه بلا سؤال المصدر: يصحّ ما صحّت تلك الحالةُ وحدها
     */
    public function __construct(
        public readonly string $key,
        public readonly ?CarbonImmutable $seenAt,
        public readonly array $values,
        public readonly array $children = [],
        public readonly bool $isGone = false,
        public readonly ?int $workedOutFrom = null,
    ) {}
}
