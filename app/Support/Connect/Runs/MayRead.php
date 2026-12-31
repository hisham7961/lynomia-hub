<?php

namespace App\Support\Connect\Runs;

use App\Support\Connect\Contracts\SaysWhetherToRead;
use App\Support\Fabric\FactScope;
use App\Support\Platform\CompanyFeatures;

/** يُقرأ لشركةٍ متى فُعِّلت القدرةُ فيها ولم يوقف أحدٌ قراءتَها. ويُسأل في كلِّ خطوة. */
final readonly class MayRead implements SaysWhetherToRead
{
    public const OFF = 'off';

    public const STOPPED = 'stopped';

    public function __construct(private Stops $stops) {}

    public function whyNot(string $company): ?string
    {
        return match (true) {
            ! CompanyFeatures::on(FactScope::FEATURE, $company) => self::OFF,
            $this->stops->among([$company]) !== [] => self::STOPPED,
            default => null,
        };
    }
}
