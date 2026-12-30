<?php

namespace App\Support\Fabric\Contracts;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use LogicException;

/**
 * لمن الحقيقةُ ومن أين جاءت. يُصنع من مصدرٍ أسنده شخصٌ إلى شركة، ولا يُصنع من طلبٍ ولا من ملفٍّ ولا ممّا أرسله مزوّد.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Fabric/Contracts/SourceScope.php
 */
final class SourceScope
{
    private function __construct(
        public readonly string $company,
        public readonly string $source,
        public readonly string $account,
        public readonly string $provider,
        public readonly ?string $currency,
        public readonly string $zone,
        public readonly ?bool $isTaxInside,
    ) {}

    /** يرمي إن لم يكن المصدرُ مسنَداً الآن: من يناديه يسأل قبله */
    public static function of(ConnectSource $source): self
    {
        if ($source->state !== ConnectSource::GIVEN) throw new LogicException('المصدرُ غيرُ مسنَدٍ إلى شركة');
        $provider = (string) ConnectAccount::query()->whereKey($source->connect_account_id)->value('provider');

        return new self((string) $source->company_id, (string) $source->id, (string) $source->connect_account_id, $provider, $source->currency, $source->zone ?: 'UTC', $source->is_tax_inside);
    }
}
