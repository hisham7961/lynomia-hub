<?php

namespace App\Support\Money;

use Brick\Math\BigDecimal;

/**
 * مصدرُ الأسعار: سلسلةٌ مؤرَّخةٌ لكلِّ زوج. الرقمُ الواحد يُبنى من مصدرٍ واحد لا من اثنين.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Money/ExchangeRates.php
 */
interface ExchangeRates
{
    /**
     * أحدثُ سعرٍ منشورٍ لا يتجاوز اليوم، أو null. `rate` = كم من `$to` تساوي وحدةً من `$from`.
     *
     * @return array{rate: BigDecimal, day: string}|null
     */
    public function latest(string $from, string $to, string $day): ?array;
}
