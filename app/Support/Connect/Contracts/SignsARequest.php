<?php

namespace App\Support\Connect\Contracts;

/**
 * توقيعٌ على الطلب لا يقوله بيانٌ كبيانات. يعيد رؤوساً ولا مخرجَ له.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Contracts/SignsARequest.php
 */
interface SignsARequest
{
    /**
     * @param  array<string, string>  $secrets
     * @param  array<string, string>  $settings
     * @return array<string, string> رؤوسٌ تُضاف
     */
    public function headers(Call $call, array $secrets, array $settings): array;
}
