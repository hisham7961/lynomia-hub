<?php

namespace Tests\Feature\AiHub;

use App\Support\Ai\Governance\AiCost;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** سباقٌ حقيقيٌّ بأربع عمليات على MySQL: ميزانيّةٌ تسع حجزين لا ينالها أكثرُ من اثنين، وكلفةٌ وصلت مرّتين معاً تُحسب مرّة */
class AiLedgerRaceTest extends TestCase
{
    private const ROUNDS = 12;

    private const WORKERS = 4;

    public function test_أربعُ_عملياتٍ_معاً(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('السباقُ بين عمليتين يحتاج خادمَ قاعدة');

        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        $period = now()->format('Y-m');
        $budgets = [];
        try {
            for ($i = 0; $i < self::ROUNDS; $i++) {
                $db->table('ai_budgets')->insert(['id' => $budgets[$i] = (string) Str::uuid(), 'key' => "race-{$i}", 'label' => 'سباق', 'scope_type' => 'purpose',
                    'scope_id' => "race-{$i}", 'period' => 'monthly', 'limit_micro' => 1200, 'currency' => 'USD', 'enforce' => 1, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now()]);
                $db->table('ai_budget_periods')->insert(['id' => (string) Str::uuid(), 'budget_id' => $budgets[$i], 'period_key' => $period, 'spent_micro' => 400,
                    'requests' => 1, 'unknown_cost_events' => 1, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
                $db->table('ai_usage_events')->insert(['id' => $id = (string) Str::uuid(), 'call_id' => $id, 'request_id' => (string) Str::uuid(), 'correlation' => "race-{$i}",
                    'status' => 'failed', 'cost_micro' => 400, 'cost_source' => AiCost::ESTIMATED, 'estimate_micro' => 400,
                    'holds' => json_encode([['budget_id' => $budgets[$i], 'period_key' => $period, 'micro' => 400]]), 'started_at' => now(), 'settled_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            }

            $at = microtime(true) + 3;
            $procs = [];
            for ($w = 0; $w < self::WORKERS; $w++) {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/ledger_worker.php'), (string) $at, (string) self::ROUNDS],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_filter(getenv(), 'is_string'));
                $procs[] = [$p, $pipes];
            }
            $sum = ['reserved' => 0, 'billed' => 0];
            foreach ($procs as [$p, $pipes]) {
                $said = stream_get_contents($pipes[1]);
                $err = stream_get_contents($pipes[2]);
                $this->assertSame(0, proc_close($p), 'سقطت عمليةٌ: ' . mb_substr($said . $err, 0, 1500));
                foreach ((array) json_decode((string) $said, true) as $k => $v) $sum[$k] += $v;
            }

            $this->assertSame(2 * self::ROUNDS, $sum['reserved'], 'حجزٌ فوق السقف أو دونه');
            $this->assertSame(self::ROUNDS, $sum['billed'], 'كلفةٌ حُسبت مرّتين، أو لم تُحسب');
            foreach ($db->table('ai_budget_periods')->whereIn('budget_id', $budgets)->orderBy('id')->get() as $row) {
                $this->assertSame([800, 250, 3, 30, 0], array_map('intval', [$row->reserved_micro, $row->spent_micro, $row->requests, $row->tokens, $row->unknown_cost_events]));
            }
        } finally {
            $db->table('ai_usage_events')->where('correlation', 'like', 'race-%')->delete();
            $db->table('ai_budget_periods')->whereIn('budget_id', $budgets)->delete();
            $db->table('ai_budgets')->whereIn('id', $budgets)->delete();
            DB::purge('race');
        }
    }
}
