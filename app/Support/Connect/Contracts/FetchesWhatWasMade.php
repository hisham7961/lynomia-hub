<?php

namespace App\Support\Connect\Contracts;

use App\Models\Connect\ConnectAccount;
use SensitiveParameter;

/**
 * يجلب تقريراً من العنوان الذي أعطاه المزوّد. العنوانُ يفتح التقريرَ لمن يعرفه، فيُسأل بلا حقٍّ منّا ولا يُكتب في رسالةٍ
 * ولا سجلٍّ ولا صفّ.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/FetchesWhatWasMade.php
 */
interface FetchesWhatWasMade
{
    /**
     * @param  string  $into  الملفُّ الذي يُكتب فيه كما هو
     * @throws Refused
     */
    public function fetch(ConnectAccount $account, string $dataset, #[SensitiveParameter] string $address, string $into): void;
}
