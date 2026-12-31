<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiHold;
use App\Models\AiOffice;
use App\Models\User;
use App\Support\Platform\Redactor;
use App\Support\Platform\SchemaCache;
use App\Support\Platform\TwoPeople;
use Illuminate\Support\Collection;

/**
 * **الإيقاف: لموظفٍ رقميّ، ولشركة، وللكل.** يُقرأ من القاعدة قبل كلِّ خطوة فيغلب عملاً بدأ قبله، ولا يُمحى حين يُرفع.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Governance/HoldBook.php
 */
final class HoldBook
{
    public const SCOPES = ['deployment' => 'الموظف الرقمي', 'office' => 'مكتب من الموظفين الرقميين', 'company' => 'كل الموظفين الرقميين في الشركة', 'everything' => 'كل الموظفين الرقميين'];

    public const AUDIT_PLACE = 'إيقاف موظف رقمي';

    public const AUDIT_LIFT = 'رفع إيقاف موظف رقمي';

    /** الإيقافُ القائمُ الذي يشمل هذا الموظفَ الرقميّ، الأوسعُ أوّلاً */
    public static function over(AiDeployment $d): ?AiHold
    {
        return self::overMany([$d])[$d->id] ?? null;
    }

    /** ولدفعةٍ باستعلامٍ واحد @param iterable<AiDeployment> $all @return array<string, AiHold> لمن عليه إيقاف */
    public static function overMany(iterable $all): array
    {
        $all = collect($all);
        if ($all->isEmpty()) return [];
        $on = AiHold::query()->where('lifted_at', null)->where(fn ($q) => $q->where('scope', 'everything')
            ->orWhere(fn ($w) => $w->where('scope', 'company')->whereIn('company_id', $all->pluck('company_id')->unique()->values()))
            ->when(Offices::ready(), fn ($o) => $o->orWhere(fn ($w) => $w->where('scope', 'office')->whereIn('office_id', $all->pluck('office_id')->filter()->unique()->values())))
            ->orWhere(fn ($w) => $w->where('scope', 'deployment')->whereIn('deployment_id', $all->pluck('id'))))
            ->oldest('placed_at')->oldest('id')->get();
        $out = [];
        foreach ($all as $d) {
            $h = $on->firstWhere('scope', 'everything') ?? $on->first(fn (AiHold $h) => $h->scope === 'company' && (string) $h->company_id === (string) $d->company_id)
                ?? $on->first(fn (AiHold $h) => $h->scope === 'office' && filled($d->office_id) && $h->office_id === $d->office_id)
                ?? $on->first(fn (AiHold $h) => $h->scope === 'deployment' && $h->deployment_id === $d->id);
            if ($h !== null) $out[$d->id] = $h;
        }

        return $out;
    }

    /** الإيقافُ القائمُ على عملٍ رقميٍّ لا يُعرف إلا بنطاقه: لكلِّ نداءِ نموذجٍ بهذا الغرض، ومنه ما لا موظفَ له (`GovernedCompletion`) */
    public static function on(?string $companyId, ?string $officeId = null, ?string $deploymentId = null): ?AiHold
    {
        if (! SchemaCache::hasTable('ai_holds')) return null;
        $of = array_filter(['company_id' => $companyId, 'office_id' => Offices::ready() ? $officeId : null, 'deployment_id' => $deploymentId], filled(...));

        return AiHold::query()->where('lifted_at', null)->where(function ($q) use ($of) {
            $q->where('scope', 'everything');
            foreach ($of as $col => $id) $q->orWhere(fn ($w) => $w->where('scope', substr($col, 0, -3))->where($col, $id));
        })->oldest('placed_at')->oldest('id')->first();
    }

    public static function mayPlace(User $u, string $scope, ?string $companyId = null, ?AiDeployment $d = null, ?AiOffice $o = null): bool
    {
        if (! TwoPeople::isPerson($u) || hub_is_client($u)) return false;

        return match ($scope) {
            'deployment' => $d !== null && (Door::manages($u, (string) $d->company_id) || Door::answers($u, $d) || Door::oversees($u, $d)),
            'office' => $o !== null && $o->state === 'open' && (Door::manages($u, (string) $o->company_id) || Offices::answers($u, $o)),
            'company' => $companyId !== null && Door::manages($u, $companyId),
            'everything' => Door::managesAll($u),
            default => false,
        };
    }

    /** من يرفع: من يملك وضعَه. والمسؤولُ عن موظفٍ أو مكتبٍ يرفع ما وضعه هو وحدَه — إيقافُ الإدارة ليس له أن يرفعه */
    public static function mayLift(User $u, AiHold $h, ?AiDeployment $d = null): bool
    {
        $d ??= $h->deployment_id === null ? null : AiDeployment::query()->find($h->deployment_id);
        $o = $h->scope === 'office' ? AiOffice::query()->find($h->office_id) : null;
        if (! self::mayPlace($u, $h->scope, $h->company_id, $d, $o)) return false;

        return Door::managesAll($u) || ($h->company_id !== null && Door::manages($u, $h->company_id)) || (string) $h->placed_by === (string) $u->id;
    }

    /** @return array{ok:bool, why?:string, hold?:AiHold} */
    public static function place(User $u, string $scope, string $why, ?string $companyId = null, ?AiDeployment $d = null, ?AiOffice $o = null): array
    {
        if (! self::mayPlace($u, $scope, $companyId, $d, $o)) return ['ok' => false, 'why' => 'لا تملك هذا الإيقاف'];
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب سبب الإيقاف'];
        $company = $scope === 'everything' ? null : ($scope === 'office' ? (string) $o?->company_id : ($d !== null ? (string) $d->company_id : $companyId));
        $office = $scope === 'office' ? ['office_id' => $o?->id] : [];
        $same = AiHold::query()->where('lifted_at', null)->where('scope', $scope)->where('company_id', $company)->where('deployment_id', $d?->id)->where($office)->oldest('id')->first();
        if ($same) return ['ok' => true, 'hold' => $same];

        $h = AiHold::create(['scope' => $scope, 'company_id' => $company, 'deployment_id' => $scope === 'deployment' ? $d?->id : null, 'why' => $why, 'placed_by' => $u->id, 'placed_at' => now()] + $office);
        hub_audit(self::AUDIT_PLACE, Staff::MODULE, $h->id, $o->name ?? $d->name ?? self::SCOPES[$scope], ['reason' => $why, 'after' => ['scope' => $scope, 'company_id' => $company] + $office]);

        return ['ok' => true, 'hold' => $h];
    }

    /** @return array{ok:bool, why?:string} */
    public static function lift(User $u, AiHold $h, string $why): array
    {
        if ($h->lifted_at !== null) return ['ok' => false, 'why' => 'رُفع هذا الإيقاف من قبل'];
        if (! self::mayLift($u, $h)) return ['ok' => false, 'why' => 'لا يرفع هذا الإيقاف إلا من وضعه أو من يدير مركز الذكاء'];
        $why = mb_substr(trim(Redactor::text($why)), 0, 300);
        if ($why === '') return ['ok' => false, 'why' => 'اكتب سبب رفع الإيقاف'];
        $h->forceFill(['lifted_by' => $u->id, 'lifted_at' => now(), 'lifted_why' => $why])->save();
        hub_audit(self::AUDIT_LIFT, Staff::MODULE, $h->id, self::SCOPES[$h->scope], ['reason' => $why, 'before' => ['why' => $h->why]]);

        return ['ok' => true];
    }

    /** القائمُ ممّا يعني هذا القارئ @param list<string> $companies @return Collection<int, AiHold> */
    public static function standing(array $companies): Collection
    {
        return AiHold::query()->where('lifted_at', null)->where(fn ($q) => $q->where('scope', 'everything')->orWhereIn('company_id', $companies))
            ->latest('placed_at')->latest('id')->get();
    }
}
