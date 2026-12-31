<?php

namespace App\Support\Connect\Contracts;

/**
 * أيُّ أرقامِ الشركة لشركة الشحن هذه: بأسمائها، وبشكل أرقامها، وإلى متى يُسأل عنها.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/WhichNumbers.php
 */
final readonly class WhichNumbers
{
    /**
     * @param  list<string>  $carriers  بأحرفٍ صغيرة
     * @param  ?string  $like  شكلُ أرقامها
     * @param  bool  $isProof  لا أحدَ غيرُها له أرقامٌ بهذا الشكل، فالرقمُ وحده يقول لمن الطرد
     */
    public function __construct(public array $carriers, public ?string $like, public bool $isProof, public int $daysBack, public int $afterItsEnd = 3) {}
}
