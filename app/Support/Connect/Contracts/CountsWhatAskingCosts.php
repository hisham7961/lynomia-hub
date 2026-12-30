<?php

namespace App\Support\Connect\Contracts;

use App\Models\Connect\ConnectAccount;

/**
 * يقول أيضاً لماذا لا يُسأل سؤالٌ له كلفة، ويعدّ كلَّ سؤالٍ قبل أن يخرج. الجوابُ رمزٌ أو null.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/CountsWhatAskingCosts.php
 */
interface CountsWhatAskingCosts extends SaysWhetherItMayCost
{
    /** @param  array{en: string, ar: string, each?: array{amount: string, currency: string}}  $costs  ما يقوله البيانُ عن كلفته */
    public function whyNot(ConnectAccount $account, array $costs): ?string;

    /** @param  array{en: string, ar: string, each?: array{amount: string, currency: string}}  $costs */
    public function count(ConnectAccount $account, array $costs): ?string;
}
