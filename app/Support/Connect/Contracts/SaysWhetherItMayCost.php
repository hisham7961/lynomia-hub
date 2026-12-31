<?php

namespace App\Support\Connect\Contracts;

use App\Models\Connect\ConnectAccount;

/**
 * هل يجوز الآن سؤالٌ له كلفة: اعتمد شخصٌ له ميزانيّةً ولم تنفد. وما دام لا أحدَ يجيب فلا يجوز.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/SaysWhetherItMayCost.php
 */
interface SaysWhetherItMayCost
{
    public function mayAsk(ConnectAccount $account): bool;
}
