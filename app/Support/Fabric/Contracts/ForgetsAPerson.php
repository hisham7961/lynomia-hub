<?php

namespace App\Support\Fabric\Contracts;

/**
 * مكانٌ آخرُ يحمل بصماتِ أشخاص، كالروابط بين العملاء. وسمُه `fabric.forgets`.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/ForgetsAPerson.php
 */
interface ForgetsAPerson
{
    /**
     * في المعاملة التي تنساه فيها الحقائق.
     *
     * @param  list<string>  $digests  كلُّ ما يدلّ على شخصٍ واحدٍ في هذه الشركة
     * @param  string  $instead  ما لا يدلّ على أحدٍ من الآن
     * @return int كم صفّاً تغيّر
     */
    public function forget(string $company, array $digests, string $instead): int;
}
