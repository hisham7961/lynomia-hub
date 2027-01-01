<?php

namespace App\Support\Connect\Shown;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectManifest;
use App\Models\User;
use App\Support\Connect\Build\Builder;
use App\Support\Connect\Build\Difference;
use App\Support\Connect\Build\VersionDesk;
use App\Support\Connect\Build\Words;
use App\Support\Connect\Build\Writers;
use App\Support\Connect\Build\WrittenManifests;

/** نسخةُ موصلٍ كما يراها من يعتمدها: ما تقوله غيرَ القائمة، بما يهمّ أوّلاً، ومن كتبها، وما يجوز للقارئ فيها. للشاشة والجوال معاً */
final class VersionPage
{
    /** @return array<string, mixed> */
    public static function of(ConnectManifest $one, User $reader): array
    {
        $before = VersionDesk::before($one);
        $may = Writers::holds($reader, $one->company_id);
        $isWaiting = $one->state === ConnectManifest::WAITING;
        $people = People::of([...$one->authors, $one->written_by, $one->decided_by, $one->shared_by]);
        $whyNot = $isWaiting && $may ? VersionDesk::unapprovable($reader, $one) : null;
        $back = $may ? VersionDesk::wouldGoBackTo($one) : null;
        $isUsed = in_array($one->state, ConnectManifest::USED, true);
        $accounts = ConnectAccount::query()->where('company_id', $one->company_id)->where('origin', ConnectAccount::WRITTEN)->where('provider', $one->key)->where('manifest_version', $one->version)->whereNotIn('state', [ConnectAccount::DISCONNECTED, ConnectAccount::RETIRED])->count();

        return self::short($one) + [
            'company' => (string) Company::query()->whereKey($one->company_id)->value('name_ar'), 'because' => $one->because, 'asks' => Difference::inShort($one->told),
            'written_by' => $people[$one->written_by] ?? null, 'authors' => array_values(array_filter(array_map(static fn (string $id): ?string => $people[$id] ?? null, $one->authors))), 'written_at' => $one->written_at,
            'decided_by' => $one->decided_by === null ? null : $people[$one->decided_by] ?? null, 'decided_at' => $one->decided_at, 'decided_why' => $one->decided_why,
            'over' => $before?->version, 'difference' => self::difference($before, $one), 'digest' => $one->digest, 'shown' => VersionDesk::seen($one, $before), 'accounts' => $accounts,
            'proven' => array_map(static fn (string $set, array $its): array => ['dataset' => Words::dataset($set), 'taken' => (int) ($its['taken'] ?? 0), 'refused' => (int) ($its['refused'] ?? 0)], array_keys((array) $one->proven), array_values((array) $one->proven)),
            'is_as_written' => WrittenManifests::isAsWritten($one),
            'why_not' => $whyNot, 'may_approve' => $isWaiting && $may && $whyNot === null, 'may_turn_down' => $isWaiting && $may, 'is_own' => in_array((string) $reader->id, $one->authors, true),
            'back_to' => $back?->version, 'may_stop' => $may && $isUsed, 'may_go_on' => $may, 'may_share' => $isUsed && $may && hub_is_owner($reader), 'is_shared' => $one->shared_at !== null,
        ];
    }

    /** @return array<string, mixed> ما يكفي في قائمة */
    public static function short(ConnectManifest $one): array
    {
        $names = (array) ($one->told['names'] ?? []);

        return ['id' => $one->id, 'key' => $one->key, 'name' => (string) ($names['ar'] ?? $one->key), 'version' => $one->version, 'state' => $one->state, 'said' => Words::of('version', $one->state), 'tone' => self::tone($one->state), 'company_id' => $one->company_id];
    }

    public static function tone(string $state): string
    {
        return match ($state) {
            ConnectManifest::IN_FORCE => 'ok', ConnectManifest::WAITING => 'wn', ConnectManifest::REFUSED, ConnectManifest::STOPPED => 'bad', default => ''
        };
    }

    /** @return array<string, array{said: string, those: list<array<string, mixed>>}> الخادمُ والسؤالُ والصلاحيةُ أوّلاً */
    public static function difference(?ConnectManifest $before, ConnectManifest $one): array
    {
        $all = [];
        foreach (Difference::of($before?->told, $one->told) as $its) {
            // الاسمُ والرقمُ يُقالان في رأس الصفحة
            if (in_array($its['at'], ['key', 'version'], true)) continue;
            $all[$its['what']] ??= ['said' => Words::of('difference', $its['what']), 'those' => []];
            $all[$its['what']]['those'][] = ['place' => Words::place($its['at']), 'change' => $its['change'], 'said' => Words::of('changes', $its['change']), 'before' => $its['before'], 'now' => $its['now'], 'is_part' => $its['is_part']];
        }

        return $all;
    }

    /** الاسمُ القصيرُ الذي كتبه شخص، بلا معرّف الشركة */
    public static function nameIn(string $key, string $company): string
    {
        $start = Builder::keyOf($company, '');

        return str_starts_with($key, $start) ? substr($key, strlen($start)) : $key;
    }
}
