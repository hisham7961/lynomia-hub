<?php

namespace App\Support\Connect\Shown;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectSource;
use App\Support\Connect\Contracts\Refused;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Runs\AccountState;
use App\Support\Connect\Runs\AccountHealth;
use App\Support\Fabric\Contracts\Covered;

/**
 * كلُّ ما يُقال به شيءٌ عن شركة: حساباتُها عند المزوّدين، وما أُسند إليها من حسابٍ تملكه شركةٌ أخرى، وما يحضره شخصٌ ملفّات.
 * وكيف حالُ كلٍّ منها يُسأل عنه حيث يُعرف (`AccountHealth`)، ولا يُحكم فيه مرّةً ثانية. وأودو في شاشته «جودة المصادر».
 *
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Enterprise/Connecting/ConnectedSystems.php
 */
final readonly class WhatIsConnected
{
    public function __construct(private AccountHealth $health, private Manifests $manifests) {}

    /**
     * @param  list<string>  $companies  التي يرى القارئُ حساباتِها
     * @return list<Connected> ما يلزمه شخصٌ أوّلاً، ثمّ بمجاله واسمه
     */
    public function of(array $companies): array
    {
        if ($companies === []) return [];
        $given = ConnectSource::whereIn('company_id', $companies)->where('state', ConnectSource::GIVEN)->get()->sortBy([['name', 'asc'], ['id', 'asc']])->values();
        $ours = ConnectAccount::whereIn('company_id', $companies)->get();
        $theirs = ConnectAccount::whereKey($given->pluck('connect_account_id')->diff($ours->modelKeys())->unique()->values()->all())->get();
        $accounts = $ours->concat($theirs);
        $does = $this->health->ofEach($accounts->where('origin', '<>', ConnectAccount::FILE), $companies);
        $names = Company::query()->whereIn('id', $companies)->pluck('name_ar', 'id')->all();
        $all = [];

        foreach ($accounts as $account) {
            $its = $given->where('connect_account_id', $account->id)->groupBy('company_id');
            $isOurs = in_array((string) $account->company_id, $companies, true);
            foreach (array_unique([...($isOurs ? [(string) $account->company_id] : []), ...array_map(strval(...), $its->keys()->all())]) as $company) {
                $all[] = $this->told($account, $company, (string) ($names[$company] ?? ''), $its->get($company)?->all() ?? [], $does[(string) $account->id][$company] ?? null);
            }
        }
        $order = array_flip(Connected::STATES);
        usort($all, static fn (Connected $one, Connected $other): int => self::placeOf($one, $order) <=> self::placeOf($other, $order));

        return $all;
    }

    /**
     * @param  array<string, int>  $order
     * @return array{bool, int|string, string, string}
     */
    private static function placeOf(Connected $one, array $order): array
    {
        return [! $one->needsSomebody(), $one->needsSomebody() ? $order[$one->state] : ($one->state === Connected::ENDED ? '~' : '').$one->area, $one->name, $one->account.$one->company];
    }

    /** @param  array<int, ConnectSource>  $sources  ما أُسند من هذا الحساب إلى هذه الشركة */
    private function told(ConnectAccount $account, string $company, string $companyName, array $sources, ?AccountState $does): Connected
    {
        $isOurs = (string) $account->company_id === $company;
        [$provider, $area] = $this->provider($account);
        $named = [];
        foreach ($sources as $one) $named[(string) $one->id] = $one->name;
        $name = $isOurs ? $account->name : implode('، ', $named);
        $its = ['account' => (string) $account->id, 'company' => $company, 'companyName' => $companyName, 'isOurs' => $isOurs, 'name' => $name === '' ? $account->name : $name, 'provider' => $provider, 'area' => $area, 'sources' => $named, 'providerKey' => $account->provider];

        if ($account->origin === ConnectAccount::FILE) return new Connected(...$its, state: Connected::BY_FILE, why: null, next: null);
        if ($does === null || $account->isOver()) return new Connected(...$its, state: Connected::ENDED, why: 'state_'.$account->state, next: null);

        // الحسابُ لشركةٍ أخرى ولا يُصلحه غيرُها. ولا يُقال هنا عنه ولا عن حقّه إلا ذلك
        $isTheirs = ! $isOurs && $does->isOfTheAccount;
        $read = array_values(array_filter($does->covered, static fn (Covered $one): bool => $one->state !== Covered::NOT_READ));
        $reached = array_values(array_filter($read, static fn (Covered $one): bool => $one->to !== null));
        usort($reached, static fn (Covered $one, Covered $other): int => $other->from <=> $one->from);
        $last = $reached[0] ?? null;
        $zones = array_column(array_map(static fn (ConnectSource $one): array => [(string) $one->id, $one->zone], $sources), 1, 0);

        return new Connected(
            ...$its, state: $does->why === Connected::NOT_HERE ? Connected::NOT_HERE : $does->state,
            why: $isTheirs ? 'the_holder_acts' : $does->why, next: $isTheirs ? null : $does->next,
            // اليومُ يومٌ بساعة مصدره
            since: $last?->from?->setTimezone(($zones[$last->source] ?? '') ?: 'UTC'),
            until: $reached !== [] && count($reached) === count($read) ? min(array_map(static fn (Covered $one) => $one->to, $reached)) : null,
            missing: self::missing($read), rightEndsAt: $isOurs ? $does->evidence['right_ends_at'] : null, lastWholeAt: $does->evidence['whole_at'],
        );
    }

    /**
     * @param  list<Covered>  $read
     * @return array<string, int>
     */
    private static function missing(array $read): array
    {
        $in = static fn (string $state): int => count(array_filter($read, static fn (Covered $one): bool => $one->state === $state));

        return array_filter([
            'never' => $in(Covered::NEVER), 'holes' => array_sum(array_map(static fn (Covered $one): int => count($one->holes), $read)),
            'late' => $in(Covered::LATE), 'halted' => $in(Covered::HALTED), 'kept_aside' => array_sum(array_map(static fn (Covered $one): int => $one->keptAside, $read)),
        ]);
    }

    /** @return array{string, string} اسمُ المزوّد ومجالُه */
    private function provider(ConnectAccount $account): array
    {
        if ($account->origin === ConnectAccount::FILE) return ['ملفات', 'file'];
        try {
            $manifest = $this->manifests->of($account);

            return [$manifest->names['ar'], $manifest->area];
        } catch (Refused) {
            return [$account->provider, 'other'];
        }
    }
}
