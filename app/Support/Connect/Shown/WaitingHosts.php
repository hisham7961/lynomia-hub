<?php

namespace App\Support\Connect\Shown;

use App\Models\Company;
use App\Models\Connect\ConnectHost;
use App\Models\User;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Said;

/** خوادمُ كتبها أشخاصٌ باليد: ما ينتظر شخصاً ثانياً، وما اعتُمد. لا يعتمد أحدٌ ما طلبه */
final class WaitingHosts
{
    /**
     * @param  list<string>  $companies  التي يرى القارئُ حساباتِها
     * @return list<array<string, mixed>> ما ينتظر أوّلاً
     */
    public static function of(array $companies, User $reader): array
    {
        if ($companies === []) return [];
        $all = ConnectHost::whereIn('company_id', $companies)->whereIn('state', [ConnectHost::ASKED, ConnectHost::APPROVED])->oldest('id')->get()->sortBy(static fn (ConnectHost $one): bool => $one->state !== ConnectHost::ASKED)->values();
        $people = People::of([...$all->pluck('asked_by'), ...$all->pluck('decided_by')]);
        $names = Company::query()->whereIn('id', $all->pluck('company_id')->unique()->all())->pluck('name_ar', 'id')->all();

        return array_values($all->map(static fn (ConnectHost $one): array => self::told($one, $people, $reader) + ['company' => (string) ($names[$one->company_id] ?? '')])->all());
    }

    /**
     * @param  array<string, string>  $people
     * @return array<string, mixed>
     */
    public static function told(ConnectHost $host, array $people, User $reader): array
    {
        $mayManage = Keepers::holds($reader, $host->company_id);
        $isAsked = $host->state === ConnectHost::ASKED;

        return [
            'id' => $host->id, 'host' => $host->host, 'state' => $host->state, 'said' => Said::of('host', $host->state), 'why' => $host->why, 'asked_at' => $host->asked_at, 'by' => $people[$host->asked_by] ?? null,
            'may_approve' => $mayManage && $isAsked && $host->asked_by !== (string) $reader->id, 'may_refuse' => $mayManage && $isAsked, 'may_take_back' => $mayManage && ! $isAsked,
        ];
    }
}
