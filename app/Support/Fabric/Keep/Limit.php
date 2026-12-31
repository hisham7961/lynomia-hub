<?php

namespace App\Support\Fabric\Keep;

use Carbon\CarbonInterface;

/**
 * كم يبقى نوعٌ عند شركة، وقاعدةُ من هي. وبلا أيّامٍ يبقى.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Keep/Limit.php
 */
final class Limit
{
    /**
     * @param  ?int  $days  أطولُ القواعد التي تقول شيئاً، متى كانت للشركة قاعدة
     * @param  ?string  $whose  `company`، أو رمزُ قاعدةٍ أطولَ من قاعدتها
     * @param  ?int  $own  ما اختارته الشركة
     */
    public function __construct(
        public readonly string $dataset,
        public readonly ?int $days = null,
        public readonly ?string $whose = null,
        public readonly ?int $own = null,
        public readonly ?int $version = null,
        public readonly ?string $setBy = null,
        public readonly ?CarbonInterface $setAt = null,
    ) {}
}
