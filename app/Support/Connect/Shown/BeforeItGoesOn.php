<?php

namespace App\Support\Connect\Shown;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectRefused;
use App\Models\Connect\ConnectRun;
use App\Models\Connect\ConnectSecret;
use App\Models\Connect\ConnectSource;
use App\Models\Connect\ConnectStop;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Runs\Stops;

/**
 * ما يُنظر فيه قبل أن تمضي قراءةٌ أُوقفت: حقوقٌ انتهت في هذه الأثناء، وحساباتٌ كانت تفشل قبل الإيقاف، وما ينتظر ويمضي
 * وحدَه، وما وُضع جانباً. لا يسأل أحداً ولا يغيّر شيئاً؛ والقرارُ لمن يرفع الإيقاف.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/BeforeItGoesOn.php
 */
final readonly class BeforeItGoesOn
{
    public function __construct(private Manifests $manifests, private Stops $stops) {}

    /**
     * @param  list<string>|null  $companies  التي يرى القارئُ حساباتِها. وnull لمن يرفع إيقافَ التنصيب كلِّه
     * @return array<string, array{count: int, look: bool}> `look` = يُنظر فيه أوّلاً، وما عداه هو ما سيقع
     */
    public function of(ConnectStop $stop, ?array $companies): array
    {
        $all = ConnectAccount::whereNotIn('state', ConnectAccount::OVER);
        if ($companies !== null) $all->whereIn('company_id', $companies);
        if ($stop->company_id !== null) $all->where('company_id', $stop->company_id);
        $accounts = $all->get()->filter(fn (ConnectAccount $one): bool => $this->stops->reaches($stop, $one));
        $ids = $accounts->modelKeys();
        $sources = ConnectSource::query()->whereIn('connect_account_id', $ids)->pluck('id')->all();
        // ما انقضى يومُه الأخيرُ يقف مع ما ينتظر أصلاً، وكلٌّ يُعدّ مرّة
        $over = ConnectSecret::query()->whereIn('connect_account_id', $ids)->where('ended_at', null)->where('key', '<>', ConnectSecret::SHORT)->where('ends_at', '<=', now())->pluck('connect_account_id')->all();
        $told = [
            'rights_over' => [$accounts->filter(static fn (ConnectAccount $one): bool => $one->state === ConnectAccount::NEEDS_AUTHORITY || in_array($one->id, $over, true))->count(), true],
            'accounts_failing' => [$accounts->filter(static fn (ConnectAccount $one): bool => $one->failing_since !== null)->count(), true],
            'connector_gone' => [$accounts->filter(fn (ConnectAccount $one): bool => $this->isGone($one))->count(), true],
            'laid_aside' => [ConnectRefused::query()->whereIn('connect_source_id', $sources)->where('state', ConnectRefused::OPEN)->count(), true],
            'readings_that_wait' => [ConnectRun::query()->whereIn('connect_source_id', $sources)->whereIn('state', ConnectRun::LIVE)->count(), false],
        ];

        return array_map(static fn (array $one): array => ['count' => $one[0], 'look' => $one[1] && $one[0] > 0], $told);
    }

    private function isGone(ConnectAccount $account): bool
    {
        if ($account->origin === ConnectAccount::FILE) return false;
        try {
            $this->manifests->of($account);

            return $this->manifests->retired($account) !== null;
        } catch (Refused) {
            return true;
        }
    }
}
