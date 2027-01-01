<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiUsageEvent;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiCost;
use App\Support\Platform\BusinessDate;
use App\Support\Platform\Counted;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * **كلفةُ الموظف الرقميّ من دفتر الاستهلاك نفسِه** (`ai_usage_events.correlation` = الجولة). لا مجموعَ محفوظٌ يفترق عنه.
 * والمجهولُ يُعدّ ولا يصير صفراً؛ وعند السقف يُحسب بتقديره.
 */
final class Money
{
    private static function events(string $deploymentId): Builder
    {
        return self::work()->tap(fn ($q) => $q->whereIn('correlation', fn ($q) => $q->select('id')->from('ai_runs')->where('deployment_id', $deploymentId)));
    }

    /** @return Builder<AiUsageEvent> */
    private static function work(): Builder
    {
        return AiUsageEvent::query()->where('feature', \App\Support\Ai\Routing\AiPurposes::WORKFORCE);
    }

    public static function monthStart(): \Illuminate\Support\Carbon
    {
        return BusinessDate::now()->startOfMonth()->setTimezone((string) config('app.timezone'));
    }

    private const KNOWN = 'COALESCE(SUM(cost_micro),0) spent, COALESCE(SUM(CASE WHEN cost_micro IS NULL THEN 1 ELSE 0 END),0) unknown';

    /** @return array{micro:int, unknown:int} */
    private static function known(Builder $q): array
    {
        $r = $q->whereNotIn('status', ['released'])->toBase()->selectRaw(self::KNOWN)->first();

        return ['micro' => (int) ($r->spent ?? 0), 'unknown' => (int) ($r->unknown ?? 0)];
    }

    /** `ofRun` لجولاتٍ معاً @param list<string> $ids @return array<string, array{spent:string, unknown:int, currency:string}> بمعرّف الجولة */
    public static function ofRuns(array $ids): array
    {
        $by = $ids === [] ? collect() : AiUsageEvent::query()->tap(fn ($q) => $q->whereIn('correlation', $ids)->whereNotIn('status', ['released']))->toBase()->groupBy('correlation')->selectRaw('correlation, ' . self::KNOWN)->orderBy('correlation')->get()->keyBy('correlation');
        $out = [];
        foreach ($ids as $id) $out[$id] = ['spent' => self::usd((int) ($by[$id]->spent ?? 0)), 'unknown' => (int) ($by[$id]->unknown ?? 0), 'currency' => AiCost::CURRENCY];

        return $out;
    }

    /** ولدفعةٍ من الموظفين معاً @param Collection<int, string> $ids @return array<string, array{micro:int, unknown:int}> */
    private static function knownOf(Collection $ids, ?\Illuminate\Support\Carbon $from = null): array
    {
        return self::work()->whereNotIn('ai_usage_events.status', ['released'])->when($from !== null, fn ($q) => $q->where('ai_usage_events.created_at', '>=', $from))->toBase()
            ->join('ai_runs', 'ai_runs.id', '=', 'ai_usage_events.correlation')->whereIn('ai_runs.deployment_id', $ids)->groupBy('ai_runs.deployment_id')
            ->selectRaw('ai_runs.deployment_id deployment, ' . self::KNOWN)->get()->mapWithKeys(fn ($r) => [(string) $r->deployment => ['micro' => (int) $r->spent, 'unknown' => (int) $r->unknown]])->all();
    }

    /** المحسوبُ على السقف: المعروفُ، وما جُهلت كلفتُه بتقديره */
    public static function counted(Builder $q): int
    {
        return (int) $q->whereNotIn('status', ['released'])->toBase()->selectRaw('COALESCE(SUM(COALESCE(cost_micro, estimate_micro, reserved_micro, 0)),0) c')->value('c');
    }

    /**
     * (C-063) محفظتا الجولة والشهر من شروطه: يُحجز عليهما مع الميزانيّات في الجملة الذرّيّة نفسها (`AiBudgets::reserve`)، ومعهما ما بقي من كلٍّ منهما الآن
     *
     * @return array{purses:list<\App\Models\AiBudget>, run:int, month:int}
     */
    public static function purses(AiDeploymentVersion $v, string $runId): array
    {
        $run = self::counted(AiUsageEvent::query()->where('correlation', $runId));
        $month = self::counted(self::events($v->deployment_id)->where('created_at', '>=', self::monthStart()));

        return ['purses' => [AiBudgets::purse($runId, 'run', 'سقف الجولة', $v->run_cap_micro, $run),
            AiBudgets::purse($v->deployment_id, BusinessDate::now()->format('Y-m'), 'سقف الشهر لهذا الموظف الرقمي', $v->month_cap_micro, $month, 'monthly')],
            'run' => $v->run_cap_micro - $run, 'month' => $v->month_cap_micro - $month];
    }

    /** متى يُفتح له شهرٌ جديد */
    public static function nextMonth(): \Illuminate\Support\Carbon
    {
        return self::monthStart()->addMonthNoOverflow();
    }

    /** @return array{month:string, total:string, cap:?string, unknown:int, month_unknown:int, currency:string} مبالغُ عشريّةٌ نصّاً */
    public static function of(AiDeployment $d): array
    {
        return self::ofMany([$d])[$d->id];
    }

    /** @param iterable<AiDeployment> $all @return array<string, array{month:string, total:string, cap:?string, unknown:int, month_unknown:int, currency:string}> */
    public static function ofMany(iterable $all): array
    {
        $by = collect($all)->keyBy('id');
        if ($by->isEmpty()) return [];
        $month = self::knownOf($by->keys(), self::monthStart());
        $ever = self::knownOf($by->keys());

        return $by->map(fn (AiDeployment $d) => ['month' => self::usd($month[$d->id]['micro'] ?? 0), 'total' => self::usd($ever[$d->id]['micro'] ?? 0),
            'cap' => $d->version === null ? null : self::usd($d->version->month_cap_micro), 'unknown' => $ever[$d->id]['unknown'] ?? 0, 'month_unknown' => $month[$d->id]['unknown'] ?? 0, 'currency' => AiCost::CURRENCY])->all();
    }

    public static function ofRun(string $runId): array
    {
        $r = self::known(AiUsageEvent::query()->where('correlation', $runId));

        return ['spent' => self::usd($r['micro']), 'unknown' => $r['unknown'], 'currency' => AiCost::CURRENCY];
    }

    /** أوصل هذا النداءُ إلى البوابة أو احتُمل أنه وصل؟ ما أُلغي قبل الإرسال لا يُعدّ */
    public static function called(string $stepId): bool
    {
        return AiUsageEvent::query()->where('request_id', $stepId)->where('status', '!=', 'released')->exists();
    }

    public static function usd(int $micro): string
    {
        return (string) BigDecimal::of($micro)->dividedBy(AiCost::SCALE, 6, RoundingMode::HALF_UP)->toScale(4, RoundingMode::HALF_UP);
    }

    /** كما تُقرأ على الشاشة */
    public static function say(string $usd): string
    {
        return BigDecimal::of($usd)->isZero() ? '0' : $usd . ' دولار';
    }

    /** والمجهولُ يُقال معها: مجموعٌ كلُّه مجهولٌ ليس صفراً، وما فيه مجهولٌ حدٌّ أدنى */
    public static function tell(string $usd, int $unknown): string
    {
        if ($unknown < 1) return self::say($usd);
        $n = Counted::of($unknown, 'call');

        return BigDecimal::of($usd)->isZero() ? "غير معلومة ({$n})" : self::say($usd) . " على الأقل، ومعها {$n} بكلفة غير معلومة";
    }

    /** من نصٍّ عشريٍّ كتبه إنسان — null إن لم يكن مبلغاً موجباً معقولاً */
    public static function micro(string $usd): ?int
    {
        $usd = trim(strtr($usd, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.']));
        if (preg_match('/^\d{1,5}(\.\d{1,4})?$/', $usd) !== 1) return null;
        $m = BigDecimal::of($usd)->multipliedBy(AiCost::SCALE)->toInt();

        return $m > 0 ? $m : null;
    }
}
