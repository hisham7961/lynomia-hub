<?php

namespace Tests\Feature\Review33;

use App\Models\{AiBudget, AiUsageEvent};
use App\Support\Ai\Governance\{AiBudgets, AiGovernance, AiLedger};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Tests\Feature\Workforce\DigitalCase;

/** مفتاحُ السقف داخل نطاقه: الهجرةُ على صفوفٍ قائمة، والمكرّرُ على العامّ */
class KeyMigrationTest extends DigitalCase
{
    private function idx(): array
    {
        return [Schema::hasIndex('ai_budgets', 'ai_budgets_key_unique'), Schema::hasIndex('ai_budgets', 'ai_budgets_scope_key_uq')];
    }

    /** مفتاحان بالاسم نفسِه على كلِّ الذكاء: كلٌّ يعدّ مرّةً، والأخفضُ يمنع، والرفضُ لا يترك حجزاً على الآخر */
    public function test_مكرّرٌ_على_العامّ_لا_يُحسب_مرّتين_ويحكم_الأخفض(): void
    {
        $mk = fn (int $lim) => AiBudget::create(['key' => 'all', 'label' => 'x', 'scope_type' => 'global', 'scope_id' => null, 'period' => 'total', 'limit_micro' => $lim, 'enforce' => true, 'enabled' => true]);
        // ما تكرّر قبل أن يقول العامُّ نطاقَه (000113) بقي فارغَ النطاق، ومن بعدها يمنعه القيد
        $a = $mk(1_000);
        DB::table('ai_budgets')->where('id', $a->id)->update(['scope_id' => null]);
        $b = $mk(3_000);
        try {
            $mk(5_000);
            $this->fail('كُتب المفتاحُ مرّتين');
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
        }
        $r = AiBudgets::reserve([], 600);
        $this->assertCount(2, $r['holds']);
        $e = AiLedger::open(['estimate_micro' => 600, 'reserved_micro' => 600, 'holds' => $r['holds']]);
        AiGovernance::settleOk($e, $r['holds'], ['cost' => 0.0005], [], 5);
        $is = fn (AiBudget $x) => array_slice(AiBudgets::status($x), 1, 2);
        $one = ['spent_micro' => 500, 'reserved_micro' => 0];
        $this->assertSame([$one, $one], [$is($a), $is($b)]);
        $this->assertFalse(AiBudgets::reserve([], 600)['ok']);
        $this->assertSame([$one, $one], [$is($a), $is($b)]);
        $this->assertSame(500, (int) AiUsageEvent::query()->sum('cost_micro'));
    }

    public function test_الهجرةُ_على_صفوفٍ_قائمةٍ_مرّتين_وتعود(): void
    {
        $m = require database_path('migrations/2027_01_12_000112_budget_key_within_its_scope.php');
        $m->down();
        $m->down();
        $this->assertSame([true, false], $this->idx());
        $row = fn (string $k, string $t, ?string $s, bool $gone = false) => DB::table('ai_budgets')->insert(['id' => (string) Str::uuid(), 'key' => $k, 'label' => 'x', 'scope_type' => $t, 'scope_id' => $s, 'period' => 'total', 'limit_micro' => 5, 'currency' => 'USD', 'enforce' => 1, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now(), 'deleted_at' => $gone ? now() : null]);
        $row('g', 'global', null); $row('c', 'company', 'x'); $row('d', 'company', 'x', true); $row(str_repeat('k', 80), 'office', str_repeat('s', 80));
        $was = DB::table('ai_budgets')->orderBy('id')->get()->toJson();
        $m->up();
        $m->up();
        $this->assertSame([false, true], $this->idx());
        $this->assertSame($was, DB::table('ai_budgets')->orderBy('id')->get()->toJson());
        $row('c', 'company', 'y');
        $m->down();
        $this->assertSame([false, true], $this->idx());   // مفتاحٌ في نطاقين: لا يعود القيد
        DB::table('ai_budgets')->where('scope_id', 'y')->delete();
        $m->down();
        $this->assertSame([true, false], $this->idx());
        $this->assertSame($was, DB::table('ai_budgets')->orderBy('id')->get()->toJson());
        $m->up();
        DB::table('ai_budgets')->delete();
    }
}
