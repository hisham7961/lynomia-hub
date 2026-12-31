<?php

namespace App\Support\Connect\Way;

use App\Models\Connect\ConnectAccount;
use Illuminate\Contracts\Cache\Repository as Cache;

/**
 * هل يرتاح حسابٌ بعد أن تعطّل مزوّدُه. يُسأل هنا بلا كلامٍ مع أحد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Breakers.php
 */
final class Breakers
{
    /** حسابٌ آخرُ عند المزوّد نفسِه له قاطعُه. */
    public static function of(ConnectAccount $account, ?Cache $cache = null): Breaker
    {
        return new Breaker($cache ?? app(Cache::class), 'connect:account:'.$account->id, failureThreshold: 5, cooldownSeconds: 60, maxCooldownSeconds: 1_800);
    }
}
