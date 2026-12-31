<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiOffice;
use App\Models\AiUsageEvent;
use App\Models\User;
use App\Support\Ai\Center\AiAccess;
use App\Support\Ai\Governance\AiCost;
use App\Support\Ai\Governance\AiLedger;
use App\Support\Ai\Routing\AiPurposes;
use Illuminate\Database\Eloquent\Builder;

/**
 * (E-007) **على من صُرف هذا الشهر:** صفوفُ `ai_usage_events` نفسُها مجموعةً على الموظف الرقميّ وعلى المكتب. لا رقمَ محفوظٌ هنا، وما لا صاحبَ له
 * سطرٌ باسمه: فمجموعُ السطور هو مجموعُ الدفتر دائماً.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Costs/{OfficeLedger,Division}.php (أُعيدت كتابتُه)
 */
final class Costs
{
    /** ما يحقّ لهذا القارئ من الدفتر: من له كلفةُ الذكاء يقرأ شركاتِه كلَّها، وغيرُه من هو مسؤولٌ عنهم أو عن مكتبهم وحدَهم @return Builder<AiUsageEvent> */
    private static function readable(User $u): Builder
    {
        $q = AiUsageEvent::query()->where('ai_usage_events.feature', AiPurposes::WORKFORCE)->where('ai_usage_events.status', '!=', 'released');
        $mine = hub_company_ids($u);
        if ($mine !== null) $q->whereIn('ai_usage_events.company_id', $mine);
        if (! AiAccess::canSeeCost($u)) $q->where(fn ($w) => $w->whereIn('ai_usage_events.deployment_id', AiDeployment::query()->where('responsible_user_id', $u->id)->select('id'))
            ->when(Offices::ready(), fn ($o) => $o->orWhereIn('ai_usage_events.office_id', AiOffice::query()->where('state', 'open')->where('responsible_user_id', $u->id)->select('id'))));

        return $q;
    }

    /**
     * هذا الشهرُ بتوقيت العمل، الأعلى كلفةً أوّلاً. null = لا قراءةَ له، أو لم تصل هجرتُها
     *
     * @return array{offices:list<array{id:?string, name:string, spent:string, unknown:int, calls:int}>, rows:list<array{id:?string, name:string, spent:string, unknown:int, calls:int}>, total:array{spent:string, unknown:int, calls:int}, currency:string}|null
     */
    public static function month(User $u): ?array
    {
        if (! Door::open($u) || ! AiLedger::tracksWork()) return null;
        $q = self::readable($u)->where('ai_usage_events.created_at', '>=', Money::monthStart());
        $sum = 'COUNT(*) calls, COALESCE(SUM(cost_micro),0) spent, COALESCE(SUM(CASE WHEN cost_micro IS NULL THEN 1 ELSE 0 END),0) unknown_n';
        $all = (clone $q)->toBase()->selectRaw($sum)->first();
        $by = (clone $q)->toBase()->selectRaw('deployment_id, ' . $sum)->groupBy('deployment_id')->get()->sortBy([['spent', 'desc'], ['deployment_id', 'asc']])->values();
        $names = AiDeployment::query()->tap(fn ($w) => $w->whereIn('id', $by->pluck('deployment_id')->filter()->values()))->pluck('name', 'id');
        $line = fn (object $r) => ['spent' => Money::usd((int) $r->spent), 'unknown' => (int) $r->unknown_n, 'calls' => (int) $r->calls];

        $office = Offices::ready() ? (clone $q)->toBase()->selectRaw('office_id, ' . $sum)->groupBy('office_id')->get()->sortBy([['spent', 'desc'], ['office_id', 'asc']])->values() : collect();
        $of = $office->pluck('office_id')->filter()->values();
        $called = $of->isEmpty() ? collect() : AiOffice::query()->tap(fn ($w) => $w->whereIn('id', $of))->pluck('name', 'id');

        return ['offices' => $of->isEmpty() ? [] : array_values($office->map(fn (object $r) => ['id' => $r->office_id === null ? null : (string) $r->office_id, 'name' => $called[(string) $r->office_id] ?? 'بلا مكتب'] + $line($r))->all()),
            'rows' => array_values($by->map(fn (object $r) => ['id' => isset($names[(string) $r->deployment_id]) ? (string) $r->deployment_id : null, 'name' => $names[(string) $r->deployment_id] ?? 'غير منسوب إلى موظف رقمي'] + $line($r))->all()),
            'total' => $line($all ?? (object) ['spent' => 0, 'unknown_n' => 0, 'calls' => 0]), 'currency' => AiCost::CURRENCY];
    }
}
