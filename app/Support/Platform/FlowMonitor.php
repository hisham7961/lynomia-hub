<?php

namespace App\Support\Platform;

use App\Models\Flow;
use App\Models\FlowRun;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * **مراقبةُ المسارات** — القارئُ الواحد لسجلّ التشغيل (`flow_runs`): يخدم شاشةَ الويب والجوال معاً.
 *
 * الكتابةُ لا تُسقط العمليّةَ الأصلية أبداً، والقراءةُ تصمت قبل وصول الهجرة (نشرٌ وصلت ملفّاتُه
 * قبل قاعدته) — فلا تسقط شاشةُ المسارات كلُّها لغياب جدولٍ إضافيّ.
 */
class FlowMonitor
{
    public const LABELS = ['ok' => 'نجح', 'partial' => 'نجح جزئياً', 'failed' => 'فشل'];

    /** @param list<array{type:string,ok:bool,error?:string}> $steps */
    public static function record(Flow $flow, string $module, string $recordId, string $event, array $steps, int $ms): void
    {
        try {
            if (! $steps || ! self::ready()) return;
            $ok = count(array_filter($steps, fn ($s) => $s['ok']));
            FlowRun::create([
                'flow_id' => $flow->getKey(), 'module' => mb_substr($module, 0, 40), 'record_id' => $recordId,
                'event' => mb_substr($event, 0, 60),
                'status' => $ok === count($steps) ? 'ok' : ($ok ? 'partial' : 'failed'),
                'steps' => $steps, 'ms' => max(0, $ms),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public static function ready(): bool
    {
        try { return Schema::hasTable('flow_runs'); } catch (\Throwable $e) { return false; }
    }

    /**
     * آخرُ التشغيلات لكلِّ مسار — الأقدمُ أوّلاً (تُقرأ شريطاً زمنيّاً).
     *
     * @param list<string> $flowIds
     * @return Collection<int|string, Collection<int, FlowRun>>
     */
    public static function recent(array $flowIds, int $per = 20): Collection
    {
        if (! $flowIds || ! self::ready()) return collect();

        // نافذةٌ واحدةٌ بدل استعلامٍ لكلِّ مسار (٨٩ مساراً = ٨٩ استعلاماً)
        $ranked = FlowRun::query()->whereIn('flow_id', $flowIds)
            ->select(['id', 'flow_id', 'status', 'created_at'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY flow_id ORDER BY id DESC) AS rn');

        $q = FlowRun::query();
        $q->fromSub($ranked, 'r')->where('rn', '<=', $per)->orderBy('id');

        return $q->get()->groupBy('flow_id');
    }

    /** أعدادُ الأيّام السبعة الأخيرة بأنواعها — سلسلةٌ كاملةٌ (اليومُ بلا تشغيلٍ صفرٌ مقيسٌ لا فراغ) */
    public static function daily(int $days = 14): array
    {
        $labels = []; $ok = []; $bad = [];
        $from = now()->startOfDay()->subDays($days - 1);
        $rows = self::ready()
            ? FlowRun::query()->where('created_at', '>=', $from)
                ->select([DB::raw('DATE(created_at) AS d'), 'status', DB::raw('COUNT(*) AS n')])
                ->groupBy('d', 'status')->toBase()->get()
            : collect();
        for ($i = 0; $i < $days; $i++) {
            $d = $from->copy()->addDays($i);
            $of = $rows->filter(fn ($r) => (string) $r->d === $d->toDateString());
            $labels[] = $d->format('m-d');
            $ok[]  = (int) $of->where('status', 'ok')->sum('n');
            $bad[] = (int) $of->where('status', '!=', 'ok')->sum('n');
        }

        return ['labels' => $labels, 'ok' => $ok, 'bad' => $bad, 'total' => array_sum($ok) + array_sum($bad), 'failed' => array_sum($bad)];
    }

    /** أحدثُ التعثّرات — ما يستحقّ نظرةً الآن */
    public static function failures(int $limit = 8): Collection
    {
        return self::ready()
            ? FlowRun::query()->where('status', '!=', 'ok')->orderByDesc('id')->limit($limit)->get()
            : collect();
    }

    public static function prune(int $days): int
    {
        return self::ready() ? FlowRun::query()->where('created_at', '<', now()->subDays(max(7, $days)))->delete() : 0;
    }
}
