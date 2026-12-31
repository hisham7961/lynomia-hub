<?php

namespace Tests\Feature\Review33;

use App\Models\{AiBudget, AiUsageEvent, Task};
use App\Support\Ai\Governance\{AiBudgets, AiGovernance, AiLedger};
use App\Support\Ai\Workforce\Orders;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Workforce\DigitalCase;

/** سقفُ المهمّة يضمّ نداءاتِها، والسقفُ العامّ يقول نطاقَه */
class AdoptTest extends DigitalCase
{
    private function cap(string $of, string $period = 'total'): AiBudget
    {
        return AiBudget::create(['key' => 'k' . Str::lower(Str::random(6)), 'label' => 'x', 'scope_type' => 'order', 'scope_id' => $of, 'period' => $period, 'limit_micro' => 9_000_000, 'enforce' => true, 'enabled' => true]);
    }

    private function opened(string $of, int $est = 1_000): AiUsageEvent
    {
        $r = AiBudgets::reserve(['order_id' => $of], $est);
        $this->assertTrue($r['ok']);

        return AiLedger::open(['estimate_micro' => $est, 'reserved_micro' => $est, 'holds' => $r['holds'], 'work' => ['order_id' => $of]]);
    }

    /** @return list<int> محجوزٌ ومصروفٌ وطلبات */
    private function on(AiBudget $b, string $key): array
    {
        $p = DB::table('ai_budget_periods')->where('budget_id', $b->id)->where('period_key', $key)->first();

        return $p === null ? [0, 0, 0] : [(int) $p->reserved_micro, (int) $p->spent_micro, (int) $p->requests];
    }

    /** سقفٌ عامٌّ مكرّرٌ بقي فارغَ النطاق: من يراه يعطّله */
    public function test_السقفُ_العامّ_المكرّرُ_يُعطَّل_من_الشاشة(): void
    {
        $a = AiBudget::create(['key' => 'g', 'label' => 'x', 'scope_type' => 'global', 'period' => 'monthly', 'limit_micro' => 5_000]);
        $id = (string) Str::uuid();
        DB::table('ai_budgets')->insert(['id' => $id, 'scope_id' => null] + (array) DB::table('ai_budgets')->where('id', $a->id)->first());
        $this->assertCount(2, AiBudgets::governing([]));
        $this->actingAs($this->owner->fresh())->identityConfirmed();
        $r = $this->post(route('ai.budgets.toggle', $id));
        $this->assertSame([302, false], [$r->status(), (bool) DB::table('ai_budgets')->where('id', $id)->value('enabled')], (string) $r->exception?->getMessage());
    }

    /** صفٌّ من نسخةٍ قديمةٍ فارغُ النطاق: يحكم ويُعرض ويُعدَّل */
    public function test_سقفٌ_عامٌّ_من_نسخةٍ_قديمة_يحكم_ويُعدَّل(): void
    {
        $a = AiBudget::create(['key' => 'g', 'label' => 'سقف قديم', 'scope_type' => 'global', 'period' => 'monthly', 'limit_micro' => 5]);
        DB::table('ai_budgets')->where('id', $a->id)->update(['scope_id' => null]);
        $this->assertFalse(AiBudgets::reserve([], 100)['ok']);
        $this->actingAs($this->owner->fresh())->identityConfirmed();
        $this->get(route('ai.budgets.index'))->assertOk()->assertSee('سقف قديم');
        $this->post(route('ai.budgets.store'), ['key' => 'g', 'label' => 'x', 'scope_type' => 'global', 'period' => 'monthly', 'limit_amount' => '1'])->assertSessionHasErrors('key');
        $this->post(route('ai.budgets.toggle', $a->id))->assertRedirect();
        $this->assertFalse((bool) $a->fresh()->enabled);
    }

    public function test_سقفٌ_شهريٌّ_عُطّل_وعاد_في_شهرٍ_آخر(): void
    {
        $of = (string) Str::uuid();
        $b = $this->cap($of, 'monthly');
        $one = $this->opened($of);
        $b->update(['enabled' => false]);
        $two = $this->opened($of);   // وهو معطّل
        $this->travelTo(\Carbon\CarbonImmutable::parse('2027-01-01 00:03', config('app.timezone')));
        $b->update(['enabled' => true]);
        $three = $this->opened($of);
        foreach ([$one, $two, $three] as $e) AiGovernance::settleOk($e, AiLedger::holdsOf($e), ['cost' => 0.0004], [], 5);
        AiBudgets::adopt($b);
        $this->assertSame([[0, 400, 1], [0, 400, 1]], [$this->on($b, '2026-12'), $this->on($b, '2027-01')]);
    }

    public function test_نداءٌ_لا_يُسوّى_وسقفُه_وُضع_بعده_ومهمّتُه_حُذفت(): void
    {
        $d = $this->hired();
        $t = $this->given($d);
        $e = $this->opened((string) $t->id);
        $b = $this->cap((string) $t->id);
        AiBudgets::adopt($b);
        $this->assertSame([1_000, 0, 1], $this->on($b, 'total'));
        Task::query()->findOrFail($t->id)->delete();
        $this->travel(3)->hours();
        $this->assertSame(1, AiLedger::expireStale());
        AiBudgets::adopt($b);
        $this->assertSame([0, 1_000, 1], $this->on($b, 'total'));
        $this->assertTrue(AiGovernance::billed($e, 300, 4));
        AiGovernance::settleOk($e, [], ['cost' => 0.9], [], 5);
        $this->assertSame([0, 300, 1], $this->on($b, 'total'));
    }

    public function test_ستّةُ_عمّالٍ_يضمّون_إلى_السقف_نفسِه_معاً(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('سباقٌ على MySQL وحدَه');
        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        [$b, $of] = [(string) Str::uuid(), (string) Str::uuid()];
        try {
            $db->table('ai_budgets')->insert(['id' => $b, 'key' => 'adopt', 'label' => 'x', 'scope_type' => 'order', 'scope_id' => $of, 'period' => 'total', 'limit_micro' => 9, 'currency' => 'USD', 'enforce' => 1, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now()]);
            for ($i = 0; $i < 60; $i++) $db->table('ai_usage_events')->insert(['id' => (string) Str::uuid(), 'request_id' => (string) Str::uuid(), 'attempt' => 1, 'relation' => 'initial', 'status' => $i % 2 ? 'ok' : 'reserved', 'cost_micro' => $i % 2 ? 700 : null, 'cost_source' => $i % 2 ? 'reported' : 'unknown', 'currency' => 'USD', 'reserved_micro' => 1000, 'estimate_micro' => 1000, 'order_id' => $of, 'started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            $at = microtime(true) + 6;
            $procs = [];
            for ($i = 0; $i < 6; $i++) {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/adopt_worker.php'), (string) $at, $b], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_filter(getenv(), 'is_string'));
                $procs[] = [$p, $pipes];
            }
            foreach ($procs as [$p, $pipes]) {
                $said = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
                $this->assertSame(0, proc_close($p), mb_substr($said, 0, 900));
            }
            $p = $db->table('ai_budget_periods')->where('budget_id', $b)->sole();
            $this->assertSame([30_000, 21_000, 60], array_map('intval', [$p->reserved_micro, $p->spent_micro, $p->requests]));
        } finally {
            foreach (['ai_usage_events' => ['order_id', $of], 'ai_budget_periods' => ['budget_id', $b], 'ai_budgets' => ['id', $b]] as $t => [$c, $v]) $db->table($t)->where($c, $v)->delete();
            DB::purge('race');
        }
    }
}
