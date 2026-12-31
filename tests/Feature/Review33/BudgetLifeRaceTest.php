<?php

namespace Tests\Feature\Review33;

use App\Models\AiUsageEvent;
use App\Support\Ai\Governance\AiGovernance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** ثماني عملياتٍ حقيقيةٍ معاً على النداءات نفسها: مقصٌّ وجوابٌ متأخرٌ وفاتورةٌ وسقفٌ يوضع على مهمّتها. كلُّ نداءٍ يُحسب مرّةً بكلفته */
class BudgetLifeRaceTest extends TestCase
{
    public function test_انتهاءٌ_وجوابٌ_وفاتورةٌ_معاً_تُحسب_مرّة(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('سباقٌ على MySQL وحدَه');
        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        [$global, $order, $task] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $ids = [];
        $n = 80;
        try {
            foreach (['global' => $global, 'order' => $order] as $type => $id) {
                $db->table('ai_budgets')->insert(['id' => $id, 'key' => 'life-' . $type, 'label' => 'x', 'scope_type' => $type, 'scope_id' => 'x', 'period' => 'total', 'limit_micro' => 9_000_000, 'currency' => 'USD', 'enforce' => 1, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $db->table('ai_budget_periods')->insert(['id' => (string) Str::uuid(), 'budget_id' => $id, 'period_key' => 'total', 'reserved_micro' => $n * 1000, 'spent_micro' => 0, 'requests' => $n, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }
            for ($i = 0; $i < $n; $i++) {
                $ids[] = $id = (string) Str::uuid();
                $db->table('ai_usage_events')->insert(['id' => $id, 'call_id' => $id, 'request_id' => (string) Str::uuid(), 'attempt' => 1, 'relation' => 'initial', 'status' => 'reserved', 'cost_source' => 'unknown', 'currency' => 'USD', 'reserved_micro' => 1000, 'estimate_micro' => 1000, 'order_id' => $task,
                    'holds' => json_encode([['budget_id' => $global, 'period_key' => 'total', 'micro' => 1000], ['budget_id' => $order, 'period_key' => 'total', 'micro' => 1000]]), 'started_at' => now()->subHours(3), 'created_at' => now(), 'updated_at' => now()]);
            }
            sort($ids);
            $procs = [];
            $at = microtime(true) + 6;
            foreach (['expire', 'answer', 'bill', 'expire', 'answer', 'bill', 'cap', 'cap'] as $do) {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/life_worker.php'), (string) $at, $do, implode(',', $ids)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_filter(getenv(), 'is_string'));
                $procs[] = [$do, $p, $pipes];
            }
            $did = ['expire' => 0, 'bill' => 0, 'answer' => 0, 'cap' => 0];
            foreach ($procs as [$do, $p, $pipes]) {
                [$said, $err] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
                $this->assertSame(0, proc_close($p), $do . ': ' . mb_substr($said . $err, 0, 1200));
                $did[$do] += (int) $said;
            }
            // وما لم تصل فاتورتُه أثناء السباق تصل بعده
            DB::setDefaultConnection('race');
            foreach (AiUsageEvent::query()->whereIn('id', $ids)->orderBy('id')->get() as $e) $did['bill'] += (int) AiGovernance::billed($e, 777, 9);
            $this->assertSame($n, $did['bill'], json_encode($did));
            $late = $db->table('ai_budgets')->where('scope_id', $task)->orderBy('id')->pluck('id')->all();
            $this->assertCount(2, $late);
            foreach ([$global, $order, ...$late] as $b) {
                $p = $db->table('ai_budget_periods')->where('budget_id', $b)->first();
                $this->assertSame([0, $n * 777, $n, 0], array_map('intval', [$p->reserved_micro, $p->spent_micro, $p->requests, $p->unknown_cost_events]), json_encode($did));
            }
            $this->assertGreaterThan(0, $did['expire'], 'لم يقع سباق');
        } finally {
            DB::setDefaultConnection('mysql');
            $db->table('ai_usage_events')->whereIn('id', $ids)->delete();
            $mine = [$global, $order, ...$db->table('ai_budgets')->where('scope_id', $task)->orderBy('id')->pluck('id')->all()];
            $db->table('ai_budget_periods')->whereIn('budget_id', $mine)->delete();
            $db->table('audits')->whereIn('record_id', $mine)->delete();
            $db->table('ai_budgets')->whereIn('id', $mine)->delete();
            DB::purge('race');
        }
    }
}
