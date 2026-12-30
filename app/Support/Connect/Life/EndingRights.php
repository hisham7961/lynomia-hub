<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSecret;
use App\Support\Connect\Runs\EndOfARight;
use App\Support\Connect\Way\Signing;

/**
 * حقوقٌ يُعرف آخرُ يومٍ لها، قاله المزوّدُ أو كتبه من أعطاها. متى جاء وقف الحساب، سُئل شيءٌ في هذه الأثناء أم لم يُسأل.
 * والتنبيهُ قبله بأيّامٍ من محرّك التنبيه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/EndingRights.php
 */
final readonly class EndingRights
{
    public function __construct(private EndOfARight $ended) {}

    /** @return int كم حساباً وقف */
    public function work(): int
    {
        $past = ConnectSecret::query()->where('ended_at', null)->where('key', '<>', ConnectSecret::SHORT)->where('ends_at', '<=', now())->orderBy('ends_at')->orderBy('id')->get(['id', 'connect_account_id']);

        return $past->pluck('connect_account_id')->unique()->filter(fn (string $account): bool => (bool) rescue(fn (): bool => $this->ends($account), false))->count();
    }

    private function ends(string $id): bool
    {
        $account = ConnectAccount::query()->find($id);
        if ($account === null || $account->isOver() || $account->state === ConnectAccount::NEEDS_AUTHORITY) return false;

        // أثناء النظر في غيره قد يكون شخصٌ وضع مكانَه آخر
        $held = Signing::rightOf($account);
        if (! ConnectSecret::query()->whereKey($held)->where('ends_at', '<=', now())->exists()) return false;

        return $this->ended->of($account, $held) && $account->refresh()->state === ConnectAccount::NEEDS_AUTHORITY;
    }
}
