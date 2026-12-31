<?php

namespace Tests\Feature\Fabric;

use App\Support\Fabric\Contracts\Taking;
use App\Support\Fabric\FactScope;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * سؤالٌ ورسالةٌ تحملان الطلباتِ نفسَها في اللحظة نفسها، كلٌّ منهما عمليةٌ واتصالٌ وحدَه، على MySQL.
 *
 * الأصل: premier-dash bcbd06372 backend/tests/Feature/Enterprise/Fabric/TwoAtOnceTakeTheSameInOnceTest.php
 */
class TwoAtOnceTakeTheSameInOnceTest extends TestCase
{
    private const TABLES = ['fabric_orders', 'fabric_order_lines', 'fabric_records'];

    public function test_two_workers_with_the_same_orders_and_one_newer_state_leave_one_fact_and_one_state_of_each(): void
    {
        $this->atOnce([
            [0, Taking::INCREMENTAL, 'placed', '2026-03-02T10:00:00Z', 'up', 'plain'],
            [0, Taking::MESSAGE, 'placed', '2026-03-02T10:00:00Z', 'down', 'plain'],
            [0, Taking::MESSAGE, 'shipped', '2026-03-03T10:00:00Z', 'down', 'plain'],
        ], function (array $came, Connection $db, string $source): void {
            $this->assertSame(120, array_sum(array_column($came, 'fresh')));
            $this->assertSame([0, 0, 0], array_column($came, 'refused'));
            $this->assertSame(360, array_sum(array_map(static fn (array $one): int => $one['fresh'] + $one['changed'] + $one['same'] + $one['older'], $came)));
            $this->assertStandsOnce($db, $source);
        });
    }

    /** من لفّ الإدخالَ بمعاملةٍ أكبرَ قرأت قبله يُعاد له من أوّلها، ولا يُكتب على ما لم يره */
    public function test_a_transaction_that_read_before_its_turn_starts_again(): void
    {
        $this->atOnce([
            [0, Taking::INCREMENTAL, 'placed', '2026-03-02T10:00:00Z', 'up', 'late'],
            [0.5, Taking::MESSAGE, 'shipped', '2026-03-03T10:00:00Z', 'up', 'plain'],
        ], function (array $came, Connection $db, string $source): void {
            $this->assertSame([2, 0], array_column($came, 'tries'));
            $this->assertSame([[0, 120], [120, 0]], array_map(static fn (array $one): array => [$one['fresh'], $one['older']], $came));
            $this->assertStandsOnce($db, $source);
        });
    }

    private function assertStandsOnce(Connection $db, string $source): void
    {
        $in = static fn (string $table) => $db->table($table)->where('connect_source_id', $source);
        $this->assertSame([120, 120, 240], array_map(static fn (string $table): int => $in($table)->count(), self::TABLES));
        $this->assertSame(120, $in('fabric_records')->whereNotNull('live_key')->count());
        $this->assertSame(['shipped'], $in('fabric_orders')->distinct()->pluck('state')->all());
        $this->assertSame('1500.000000', $in('fabric_orders')->sum('total'));
        // وكلُّ حقيقةٍ على الحالة القائمة
        $this->assertSame(120, $in('fabric_orders')->whereIn('fabric_record_id', $in('fabric_records')->whereNotNull('live_key')->pluck('id'))->count());
    }

    /**
     * @param  list<array{0: float|int, 1: string, 2: string, 3: string, 4: string, 5: string}>  $workers  بعد كم ثانيةٍ يبدأ، ثم وسائطُه
     * @param  callable(list<array<string, int>>, Connection, string): void  $then
     */
    private function atOnce(array $workers, callable $then): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('عملان معاً يحتاجان خادمَ قاعدة');

        // اتصالٌ خارج معاملة الاختبار: ما يكتبه تراه العمليات، ويُمحى في النهاية بيده
        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        [$company, $account, $source] = [(string) Str::uuid(), (string) Str::uuid(), (string) Str::uuid()];
        try {
            $db->table('companies')->insert(['id' => $company, 'name_ar' => 'شركةُ السباق', 'created_at' => now(), 'updated_at' => now()]);
            $db->table('connect_accounts')->insert(['id' => $account, 'company_id' => $company, 'provider' => 'invented', 'name' => 'سباق', 'state' => 'active', 'created_at' => now(), 'updated_at' => now()]);
            $db->table('connect_sources')->insert(['id' => $source, 'company_id' => $company, 'connect_account_id' => $account, 'held_by' => $company, 'kind' => 'store', 'source_key' => 'race', 'live_key' => $source,
                'name' => 'سباق', 'currency' => 'KWD', 'state' => 'given', 'created_at' => now(), 'updated_at' => now()]);
            $db->table('company_features')->insert(['id' => (string) Str::uuid(), 'company_id' => $company, 'feature_key' => FactScope::FEATURE, 'enabled' => true, 'reason' => 'سباق', 'created_at' => now(), 'updated_at' => now()]);
            $at = microtime(true) + 3;
            $running = [];
            foreach ($workers as $its) {
                $process = proc_open([PHP_BINARY, base_path('tests/Support/fabric_worker.php'), (string) ($at + $its[0]), $source, ...array_slice($its, 1)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_filter(getenv(), 'is_string'));
                $running[] = [$process, $pipes];
            }
            $came = [];
            foreach ($running as [$process, $pipes]) {
                [$said, $err] = [(string) stream_get_contents($pipes[1]), (string) stream_get_contents($pipes[2])];
                $this->assertSame(0, proc_close($process), 'سقطت عمليّة: ' . mb_substr($said . $err, 0, 1500));
                $came[] = (array) json_decode($said, true);
            }
            $then($came, $db, $source);
        } finally {
            foreach ([...self::TABLES, 'fabric_turns'] as $table) $db->table($table)->where('connect_source_id', $source)->delete();
            $db->table('company_features')->where('company_id', $company)->delete();
            $db->table('connect_sources')->where('id', $source)->delete();
            $db->table('connect_accounts')->where('id', $account)->delete();
            $db->table('companies')->where('id', $company)->delete();
            DB::purge('race');
        }
    }
}
