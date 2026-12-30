<?php

namespace App\Support\Connect\Way;

use App\Models\Connect\ConnectAccount;
use App\Support\Connect\Contracts\SaysWhetherItMayCost;
use App\Support\Connect\Contracts\SaysWhetherToRead;

/**
 * يقوم حيث لا يجيب أحدٌ بعدُ أمفعَّلةٌ القدرةُ وأيجوز ما يكلّف. والجوابُ لا.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/NobodySaysSo.php
 */
final class NobodySaysSo implements SaysWhetherItMayCost, SaysWhetherToRead
{
    public function whyNot(string $company): string
    {
        return 'off';
    }

    public function mayAsk(ConnectAccount $account): bool
    {
        return false;
    }
}
