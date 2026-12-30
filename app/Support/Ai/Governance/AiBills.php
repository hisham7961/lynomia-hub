<?php

namespace App\Support\Ai\Governance;

use App\Models\AiUsageEvent;
use App\Support\Ai\Gateway\AiBreaker;
use App\Support\Ai\Gateway\AiGateway;
use App\Support\Ai\Gateway\LiteLlmAdmin;

/**
 * **الكلفةُ التي لم تصل مع الجواب** (C-006): مهلةٌ انقضت عندنا وأتمّت البوّابةُ النداء، أو مسارٌ مات في وسطه، أو ردٌّ بلا كلفة.
 * سُوّيت بتقديرٍ أو بلا رقم، والبوّابةُ تعرف رقمَها. فيُقرأ سجلُّ إنفاقها للمدّة كلِّها ويُطابَق بمعرّف النداء الذي أرسلناه.
 *
 * والصفرُ عندها ليس فاتورة: تكتبه لما أخفق ولما لا تعرف سعرَه، فيبقى التقدير.
 */
final class AiBills
{
    /** البوّابةُ تكتب سجلَّها على دفعات، ونداءٌ لم يظهر فيه بعد يومين لن يظهر */
    public const AFTER_MINUTES = 2;

    public const UNTIL_HOURS = 48;

    /** فرقُ الساعتين بين الخادمين */
    private const SKEW_MINUTES = 10;

    private const ROWS = 500;

    /** عشرون صفحةً من هذه عشرةُ آلافِ صفّ: حدُّ ما تعدّه البوّابة */
    private const PAGE = 500;

    private const PAGES = 20;

    /**
     * @return array{waiting: int, billed: int, why: ?string} كم كان ينتظر، وكم وصلت كلفتُه، ولماذا لم يُقرأ السجلّ
     */
    public static function collect(): array
    {
        $q = AiLedger::unbilled();
        $q->whereBetween('started_at', [now()->subHours(self::UNTIL_HOURS), now()->subMinutes(self::AFTER_MINUTES)])
            ->orderBy('started_at')->orderBy('id')->limit(self::ROWS);
        $rows = $q->get(['id', 'call_id', 'started_at']);
        $out = ['waiting' => $rows->count(), 'billed' => 0, 'why' => null];
        if ($rows->isEmpty()) return $out;
        if (! AiGateway::enabled()) return ['why' => AiGateway::whyNotReady()] + $out;
        if (AiBreaker::nextAt()?->isFuture()) return ['why' => 'البوّابةُ متوقّفةٌ الآن'] + $out;

        $read = self::read($rows->first()->started_at->copy()->subMinutes(self::SKEW_MINUTES),
            $rows->last()->started_at->copy()->addMinutes(self::SKEW_MINUTES), $rows->pluck('id', 'call_id')->all());
        foreach ($rows as $row) {
            $bill = $read['bills'][$row->id] ?? null;
            if ($bill !== null) $out['billed'] += (int) AiGovernance::billed($row, (int) AiCost::toMicro($bill['cost']), $bill['tokens']);
        }

        return ['why' => $read['why']] + $out;
    }

    /**
     * سجلُّ المدّة صفحةً صفحة، ولا يبقى منه إلا ما يخصّ نداءاتِنا. ونداءٌ أعادته البوّابةُ على نشرةٍ أخرى له أكثرُ من صفّ، فكلفتُه مجموعُها.
     * والكلفةُ تُكتب مرّةً واحدة: فإن انقطعت القراءةُ تُرك ما في آخر صفحةٍ قُرئت للجولة التالية، فقد تكون له بقيّة.
     * وصفٌّ يُكتب عندها أثناء القراءة يزيح ما بعده، فيعود في صفحتين ويُعدّ مرّة.
     *
     * @param  array<string, string>  $ours  معرّفُ النداء ⇒ معرّفُ صفِّه
     * @return array{bills: array<string, array{cost: float, tokens: ?int}>, why: ?string}
     */
    private static function read(\DateTimeInterface $from, \DateTimeInterface $to, array $ours): array
    {
        $bills = $last = $counted = [];
        for ($page = 1; $page <= self::PAGES; $page++) {
            $res = LiteLlmAdmin::spendBetween($from, $to, $page, self::PAGE);
            if (! $res['ok']) return ['bills' => array_diff_key($bills, $last), 'why' => (string) $res['error']];

            $last = [];
            $log = is_array($res['data']['data'] ?? null) ? $res['data']['data'] : [];
            foreach ($log as $line) {
                $meta = is_string($line['metadata'] ?? null) ? json_decode($line['metadata'], true) : ($line['metadata'] ?? null);
                $id = $ours[(string) ($meta['litellm_call_id'] ?? '')] ?? $ours[(string) ($line['request_id'] ?? '')] ?? null;
                $cost = is_numeric($line['spend'] ?? null) ? (float) $line['spend'] : 0.0;
                if ($id === null || $cost <= 0) continue;
                $last[$id] = true;
                $row = (string) ($line['request_id'] ?? '');
                if ($row !== '' && isset($counted[$row])) continue;
                $counted[$row] = true;

                $tokens = is_numeric($line['total_tokens'] ?? null) ? (int) $line['total_tokens'] : null;
                $bills[$id] = ['cost' => ($bills[$id]['cost'] ?? 0.0) + $cost,
                    'tokens' => $tokens === null ? ($bills[$id]['tokens'] ?? null) : ($bills[$id]['tokens'] ?? 0) + $tokens];
            }
            // البوّابةُ لا تعدّ بعد هذا الحدّ، فصفحةٌ ممتلئةٌ عنده ليست آخرَ السجلّ
            $more = $page < (int) ($res['data']['total_pages'] ?? 1) || ($page === self::PAGES && count($log) >= self::PAGE);
            if ($log === [] || ! $more) return ['bills' => $bills, 'why' => null];
        }

        return ['bills' => array_diff_key($bills, $last), 'why' => 'قُرئ أوّلُ ' . self::PAGES * self::PAGE . ' صفٍّ من السجلِّ وفيه أكثر'];
    }
}
