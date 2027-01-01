<?php

namespace App\Support\Ai\Workforce;

use App\Models\AiReview;
use App\Models\AiRun;

/**
 * **جودةُ عمله من قرارات البشر على مسوداته (E-011)**: ما قُبل من أوّل مرّة، ولماذا أُعيد غيرُه، وما قاله المراجعون. لا تقديرَ نموذجٍ لعمل نموذج.
 * الأصل: premier-dash bcbd06372 backend/app/Domain/Workforce/Quality/Measures.php (أُعيدت كتابتُه)
 */
final class Quality
{
    public const DAYS = 90;

    /** دونها لا نسبةَ تُقال */
    public const ENOUGH = 5;

    /**
     * @return array{days:int, decided:int, first:?int, why:?string, accepted:int, returned:int, faults:list<array{label:string, n:int}>, reviewed:int, reviewed_ok:int} `first` نسبةٌ مئويّة، وnull مع سببها
     */
    public static function of(string $deploymentId): array
    {
        $from = now()->subDays(self::DAYS);
        $all = AiRun::query()->where('deployment_id', $deploymentId)->tap(fn ($q) => $q->whereIn('state', ['accepted', 'returned']))->whereNotNull('decided_by')->where('decided_at', '>=', $from)->toBase()
            ->selectRaw('state, number, ' . (Reviews::ready() ? 'fault' : 'NULL AS fault') . ', COUNT(*) n')->groupBy('state', 'number')->when(Reviews::ready(), fn ($q) => $q->groupBy('fault'))->get();
        $n = fn (\Closure $is): int => (int) $all->filter($is)->sum('n');
        $firsts = $n(fn ($r) => (int) $r->number === 1);
        $faults = [];
        foreach (Reviews::FAULTS as $k => $label) if (($x = $n(fn ($r) => $r->state === 'returned' && $r->fault === $k)) > 0) $faults[] = ['label' => $label, 'n' => $x];
        usort($faults, fn (array $a, array $b) => $b['n'] <=> $a['n']);
        $said = Reviews::ready() ? AiReview::query()->where('deployment_id', $deploymentId)->where('reviewed_at', '>=', $from)->toBase()->selectRaw('verdict, COUNT(*) n')->groupBy('verdict')->pluck('n', 'verdict') : collect();

        return ['days' => self::DAYS, 'decided' => $n(fn () => true), 'first' => $firsts < self::ENOUGH ? null : intdiv(100 * $n(fn ($r) => $r->state === 'accepted' && (int) $r->number === 1) + intdiv($firsts, 2), $firsts),
            'why' => $firsts < self::ENOUGH ? 'أقل من ' . self::ENOUGH . ' مسودات حُسمت من أول مرة، فلا نسبة بعد' : null, 'accepted' => $n(fn ($r) => $r->state === 'accepted'), 'returned' => $n(fn ($r) => $r->state === 'returned'),
            'faults' => $faults, 'reviewed' => (int) $said->sum(), 'reviewed_ok' => (int) ($said['ok'] ?? 0)];
    }
}
