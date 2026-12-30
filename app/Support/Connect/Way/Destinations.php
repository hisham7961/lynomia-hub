<?php

namespace App\Support\Connect\Way;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectHost;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifest;
use App\Support\Connect\Manifest\ManifestCheck;

/**
 * أيَّ مضيفٍ يجوز لحسابٍ أن يسأل. ما يسمّيه بيانُ Hub يقوم كما هو. وما كتبه شخص، كاسم نظامٍ لهم، يعتمده للشركة شخصٌ آخر.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Way/Destinations.php
 */
final class Destinations
{
    /**
     * @param  ?string  $written  كما يسمّيه السؤال، وnull لأوّل مضيفٍ في البيان
     * @throws Refused
     */
    public function host(ConnectAccount $account, Manifest $manifest, ?string $written): string
    {
        $written ??= $manifest->hosts[0];
        $host = $manifest->hostsFor(self::settings($account, $manifest))[$written] ?? '';

        if (! ManifestCheck::isAName($host)) {
            throw new Refused(Refused::NOT_ASKED, 'host_not_named');
        }

        if ($this->needsApproval($account, $written) && ! ConnectHost::query()->where('company_id', $account->company_id)->where('host', $host)->where('state', ConnectHost::APPROVED)->exists()) {
            throw new Refused(Refused::NOT_ASKED, 'host_not_approved');
        }

        return $host;
    }

    public function needsApproval(ConnectAccount $account, string $written): bool
    {
        return $account->origin !== ConnectAccount::SHIPPED || Manifest::ownHost($written) !== null;
    }

    /** @return array<string, string> ما كُتب لهذا الحساب، ممّا يطلبه بيانُه وحده */
    public static function settings(ConnectAccount $account, Manifest $manifest): array
    {
        return array_map(strval(...), array_filter(array_intersect_key((array) $account->settings, $manifest->settings), is_scalar(...)));
    }
}
