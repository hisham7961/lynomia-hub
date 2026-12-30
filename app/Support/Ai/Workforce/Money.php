<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiDeployment;
use App\Models\AiDeploymentVersion;
use App\Models\AiUsageEvent;
use App\Support\Ai\Governance\AiCost;
use App\Support\Platform\BusinessDate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;

/**
 * **كلفةُ الموظف الرقميّ من دفتر الاستهلاك نفسِه** (`ai_usage_events.correlation` = الجولة). لا مجموعَ محفوظٌ يفترق عنه.
 * والمجهولُ يُعدّ ولا يصير صفراً؛ وعند السقف يُحسب بتقديره.
 */
final class Money
{
    private static function events(string $deploymentId): Builder
    {
        return AiUsageEvent::query()->where('feature', \App\Support\Ai\Routing\AiPurposes::WORKFORCE)
            ->tap(fn ($q) => $q->whereIn('correlation', fn ($q) => $q->select('id')->from('ai_runs')->where('deployment_id', $deploymentId)));
    }

    private static function monthStart(): \Illuminate\Support\Carbon
    {
        return BusinessDate::now()->startOfMonth()->setTimezone((string) config('app.timezone'));
    }

    /** @return array{micro:int, unknown:int} */
    private static function known(Builder $q): array
    {
        $r = $q->whereNotIn('status', ['released'])->toBase()
            ->selectRaw('COALESCE(SUM(cost_micro),0) spent, COALESCE(SUM(CASE WHEN cost_micro IS NULL THEN 1 ELSE 0 END),0) unknown')->first();

        return ['micro' => (int) ($r->spent ?? 0), 'unknown' => (int) ($r->unknown ?? 0)];
    }

    /** المحسوبُ على السقف: المعروفُ، وما جُهلت كلفتُه بتقديره */
    private static function counted(Builder $q): int
    {
        return (int) $q->whereNotIn('status', ['released'])->toBase()->selectRaw('COALESCE(SUM(COALESCE(cost_micro, estimate_micro, reserved_micro, 0)),0) c')->value('c');
    }

    /** ما بقي من سقفَي الجولة والشهر، بأصغرهما */
    public static function left(AiDeploymentVersion $v, string $runId): int
    {
        $run = self::counted(AiUsageEvent::query()->where('correlation', $runId));
        $month = self::counted(self::events($v->deployment_id)->where('created_at', '>=', self::monthStart()));

        return min($v->run_cap_micro - $run, $v->month_cap_micro - $month);
    }

    /** @return array{month:string, total:string, cap:?string, unknown:int, currency:string} مبالغُ عشريّةٌ نصّاً */
    public static function of(AiDeployment $d): array
    {
        $month = self::known(self::events($d->id)->where('created_at', '>=', self::monthStart()));
        $all = self::known(self::events($d->id));

        return ['month' => self::usd($month['micro']), 'total' => self::usd($all['micro']), 'cap' => $d->version === null ? null : self::usd($d->version->month_cap_micro),
            'unknown' => $all['unknown'], 'currency' => AiCost::CURRENCY];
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

    /** من نصٍّ عشريٍّ كتبه إنسان — null إن لم يكن مبلغاً موجباً معقولاً */
    public static function micro(string $usd): ?int
    {
        $usd = trim(strtr($usd, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.']));
        if (preg_match('/^\d{1,5}(\.\d{1,4})?$/', $usd) !== 1) return null;
        $m = BigDecimal::of($usd)->multipliedBy(AiCost::SCALE)->toInt();

        return $m > 0 ? $m : null;
    }
}
