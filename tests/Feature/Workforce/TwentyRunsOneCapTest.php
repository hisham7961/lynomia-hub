<?php

namespace Tests\Feature\Workforce;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** (C-063) عشرون جولةً في عشرين عمليةً حقيقيةً معاً على سقفٍ واحدٍ يسع سبعاً: سبعٌ لا أكثر ولا أقل، على MySQL وعلى ملفّ SQLite */
class TwentyRunsOneCapTest extends TestCase
{
    private const RUNS = 20;

    /** @return array<string, array{0:string}> */
    public static function caps(): array
    {
        return ['سقف مكتب' => ['office'], 'سقف مهمة' => ['order']];
    }

    #[DataProvider('caps')]
    public function test_عشرون_جولةً_معاً_لا_تتجاوز_السقف(string $scope): void
    {
        $env = array_filter(getenv(), 'is_string');
        $file = null;
        if (DB::getDriverName() === 'mysql') {
            config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        } else {
            // قاعدةُ الاختبار في الذاكرة لا يشترك فيها اثنان: ملفٌّ له الجداولُ نفسُها
            touch($file = tempnam(sys_get_temp_dir(), 'purse'));
            config(['database.connections.race' => ['database' => $file, 'busy_timeout' => 20000] + config('database.connections.sqlite')]);
            foreach (DB::table('sqlite_master')->whereIn('tbl_name', ['ai_budgets', 'ai_budget_periods', 'ai_usage_events', 'settings'])->whereNotNull('sql')->orderByDesc('type')->orderBy('name')->pluck('sql') as $sql) DB::connection('race')->statement($sql);
            $env = ['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $file, 'DB_BUSY_TIMEOUT' => '20000'] + $env;
        }
        $db = DB::connection('race');
        [$budget, $office, $order] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        $runs = array_map(fn () => (string) Str::uuid(), range(1, self::RUNS));
        try {
            $db->table('ai_budgets')->insert(['id' => $budget, 'key' => 'purse-' . $scope, 'label' => 'سباق', 'scope_type' => $scope, 'scope_id' => $scope === 'office' ? $office : $order, 'period' => 'monthly',
                'limit_micro' => 750, 'currency' => 'USD', 'enforce' => 1, 'enabled' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $at = microtime(true) + 6;
            $procs = [];
            foreach ($runs as $run) {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/purse_worker.php'), (string) $at, $office, $scope === 'order' ? $order : (string) Str::uuid(), $run], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
                $procs[] = [$p, $pipes];
            }
            [$won, $again] = [0, 0];
            foreach ($procs as [$p, $pipes]) {
                [$said, $err] = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
                $this->assertSame(0, proc_close($p), 'سقطت عملية: ' . mb_substr($said . $err, 0, 1500));
                $r = (array) json_decode((string) $said, true);
                $won += (int) $r['won'];
                $again += (int) $r['again'];
            }
            $this->assertSame([7, self::RUNS - 7], [$won, $again], 'من مُنع يعرف متى يعود');
            $row = $db->table('ai_budget_periods')->where('budget_id', $budget)->first();
            $this->assertSame([0, 700, 7, 70], array_map('intval', [$row->reserved_micro, $row->spent_micro, $row->requests, $row->tokens]));
            // ومن مُنع على سقف المكتب لا يبقى له حجزٌ في محفظته
            $this->assertSame([0, 700], array_map('intval', array_values((array) $db->table('ai_budget_periods')->whereIn('budget_id', $runs)->selectRaw('SUM(reserved_micro) r, SUM(spent_micro) s')->first())));
        } finally {
            if ($file === null) {
                $db->table('ai_budget_periods')->whereIn('budget_id', [$budget, ...$runs])->delete();
                $db->table('ai_budgets')->where('id', $budget)->delete();
            }
            DB::purge('race');
            if ($file !== null) @unlink($file);
        }
    }
}
