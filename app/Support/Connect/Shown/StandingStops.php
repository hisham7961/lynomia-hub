<?php

namespace App\Support\Connect\Shown;

use App\Models\Company;
use App\Models\Connect\ConnectAccount;
use App\Models\Connect\ConnectStop;
use App\Models\User;
use App\Support\Connect\Life\Keepers;
use App\Support\Connect\Manifest\Manifests;
use App\Support\Connect\Said;

/**
 * القراءةُ الموقوفة: ما أوقفته شركاتُ القارئ، وما أُوقف في التنصيب كلِّه. ولماذا ومن فيما يخصّ التنصيبَ يقف عند مالكه.
 *
 * الأصل: premier-dash bcbd06372 backend/app/Http/Controllers/Api/V1/Enterprise/Runs/StopsController.php
 */
final readonly class StandingStops
{
    public function __construct(private Manifests $manifests, private BeforeItGoesOn $before) {}

    /**
     * @param  list<string>  $companies  التي يرى القارئُ حساباتِها
     * @return list<array<string, mixed>> ما يخصّ التنصيبَ كلَّه أوّلاً
     */
    public function of(array $companies, User $reader): array
    {
        $all = ConnectStop::standing()->where(static fn ($its) => $its->whereNull('company_id')->orWhereIn('company_id', $companies))->oldest('id')->get();
        if ($all->isEmpty()) return [];
        $people = People::of($all->pluck('stopped_by'));
        $names = Company::query()->whereIn('id', $all->pluck('company_id')->filter()->unique()->all())->pluck('name_ar', 'id')->all();
        $accounts = ConnectAccount::query()->whereKey($all->pluck('connect_account_id')->filter()->unique()->all())->pluck('name', 'id')->all();
        $isOwner = hub_is_owner($reader);
        $said = [];

        foreach ($all->sortBy(static fn (ConnectStop $one): bool => $one->company_id !== null) as $one) {
            $isForAll = $one->company_id === null;
            $mayLift = $isForAll ? $isOwner : Keepers::holds($reader, $one->company_id);
            $said[] = [
                'id' => $one->id, 'is_for_all' => $isForAll, 'what' => $this->what($one, $accounts), 'company' => $isForAll ? null : (string) ($names[$one->company_id] ?? ''), 'since' => $one->stopped_at, 'until' => $one->until,
                'why' => $isForAll && ! $isOwner ? null : $one->why, 'by' => $isForAll && ! $isOwner ? null : $people[$one->stopped_by] ?? null, 'may_lift' => $mayLift,
                'before' => $mayLift ? array_filter($this->before->of($one, $isForAll ? null : $companies), static fn (array $its): bool => $its['count'] > 0) : [],
            ];
        }

        return $said;
    }

    /** @param  array<string, string>  $accounts */
    private function what(ConnectStop $stop, array $accounts): string
    {
        return match ($stop->scope) {
            ConnectStop::ACCOUNT => 'حساب «'.($accounts[(string) $stop->connect_account_id] ?? '').'»',
            ConnectStop::PROVIDER => 'كل حسابات '.($this->manifests->newest(ConnectAccount::SHIPPED, (string) $stop->provider, (string) $stop->company_id)->names['ar'] ?? $stop->provider),
            ConnectStop::AREA => 'كل ما في مجال «'.Said::of('area', $stop->area).'»',
            default => $stop->company_id === null ? Said::of('scope', 'everywhere') : 'كل ما يخص الشركة',
        };
    }
}
