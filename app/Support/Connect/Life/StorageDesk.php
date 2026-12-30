<?php

namespace App\Support\Connect\Life;

use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectStorage;
use App\Models\User;

/**
 * اسمُ مخزنٍ كاملٌ أجاب به مزوّد، وشخصٌ يقول «نعم» أو «لا» لهذا الاسم وحده ولهذا الحساب وحده. لا يُرسَل إليه شيءٌ منّا،
 * فيكفيه شخصٌ واحد؛ وما يُجلب منه يُقرأ كما يُقرأ كلُّ جواب.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Connect/Life/StorageDesk.php
 */
final readonly class StorageDesk
{
    public function __construct(private AccountDesk $desk) {}

    /** @param  string  $host  الاسمُ الذي عُرض. وغيرُه في هذه الأثناء ليس ما قيل له «نعم» */
    public function decide(ConnectAccount $account, int $storage, bool $isApproved, string $host, User $by): ConnectAccount
    {
        return $this->desk->move($account, null, function (ConnectAccount $now) use ($storage, $isApproved, $host, $by): void {
            if ($now->isOver()) throw NotSo::because('account_is_over');
            $its = ConnectStorage::query()->where('connect_account_id', $now->id)->lockForUpdate()->findOrFail($storage);
            if ($its->host !== $host) throw NotSo::because('look_again');
            $to = match (true) {
                $isApproved => ConnectStorage::APPROVED,
                $its->state === ConnectStorage::APPROVED => ConnectStorage::TAKEN_BACK,
                default => ConnectStorage::REFUSED,
            };
            if ($its->state === $to || (! $isApproved && $its->state === ConnectStorage::TAKEN_BACK)) throw NotSo::because('decided_like_this');
            $its->update(['state' => $to, 'decided_by' => (string) $by->id, 'decided_at' => now()]);
            $this->desk->written($now, "storage_{$to}", $now->state, $by, ['host' => $host]);
        });
    }
}
