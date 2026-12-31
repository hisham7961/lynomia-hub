<?php

namespace App\Support\Connect\Contracts;

use App\Models\Connect\ConnectAccount;

/**
 * المخرجُ الوحيد إلى مزوّد. يسأل ما يسمّيه البيانُ القائمُ لهذا الحساب قراءةً، ولا شيءَ غيرَه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/AsksAProvider.php
 */
interface AsksAProvider
{
    /** @throws Refused */
    public function ask(ConnectAccount $account, Call $call): Reply;
}
