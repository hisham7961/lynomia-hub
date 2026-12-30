<?php

namespace App\Support\Money;

/** لا سعرَ للزوج في هذا اليوم أو سعرُه أقدمُ من الحدّ — ولا يُفترض ١ أبداً. الأصل: premier-dash bcbd06372 backend/app/Domain/Money/MissingExchangeRateException.php */
final class MissingExchangeRateException extends \RuntimeException
{
    public function __construct(public readonly string $from, public readonly string $to, public readonly string $onDay)
    {
        parent::__construct("لا سعرَ صرفٍ صالحاً من {$from} إلى {$to} في {$onDay}");
    }
}
