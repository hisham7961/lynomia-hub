<?php

namespace App\Support\Money;

/** جُمعت عملتان بلا تحويل — خطأُ برمجةٍ لا حالةٌ تُعرض. الأصل: premier-dash bcbd06372 backend/app/Domain/Money/MixedCurrencyException.php */
final class MixedCurrencyException extends \LogicException
{
}
