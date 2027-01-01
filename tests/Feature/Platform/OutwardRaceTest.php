<?php

namespace Tests\Feature\Platform;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** عاملان يُفرغان الصفَّ في اللحظة نفسها: كلُّ رسالةٍ تخرج مرّةً، ولها قرارٌ واحد */
class OutwardRaceTest extends TestCase
{
    use RefreshDatabase;

    private const MANY = 60;

    public function test_two_workers_send_each_message_once(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('السباقُ بين عمليتين يحتاج خادمَ قاعدة');

        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        $tag = 'outrace-' . Str::lower(Str::random(8));
        $ids = [];
        try {
            for ($i = 0; $i < self::MANY; $i++) {
                $db->table('outbox')->insert(['id' => $ids[] = (string) Str::uuid(), 'kind' => 'letter', 'channel' => 'mail', 'target' => 'someone@outside.test', 'text' => "{$tag} {$i}", 'state' => 'queued', 'created_at' => now()->subMinute()]);
            }
            $at = microtime(true) + 3;
            $procs = [];
            foreach ([1, 2] as $_) {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/outbox_race_worker.php'), (string) $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_filter(getenv(), 'is_string'));
                $procs[] = [$p, $pipes];
            }
            $sent = [];
            foreach ($procs as [$p, $pipes]) {
                $out = (string) stream_get_contents($pipes[1]);
                $err = (string) stream_get_contents($pipes[2]);
                proc_close($p);
                $this->assertIsArray($got = json_decode($out, true), $out . $err);
                $sent = [...$sent, ...$got];
            }
            $this->assertCount(self::MANY, $sent);
            $this->assertCount(self::MANY, array_unique($sent), 'خرجت رسالةٌ مرّتين');
            $this->assertSame(self::MANY, $db->table('outbox')->whereIn('id', $ids)->where('state', 'sent')->count());
            $this->assertSame(self::MANY, $db->table('outward_decisions')->whereIn('id', $db->table('outbox')->whereIn('id', $ids)->select('outward_id'))->count());
        } finally {
            $its = $db->table('outbox')->whereIn('id', $ids)->pluck('outward_id')->filter()->all();
            $db->table('outbox')->whereIn('id', $ids)->delete();
            $db->table('outward_decisions')->whereIn('id', $its)->delete();
            $db->table('settings')->where('key', 'like', 'heartbeat.outbox%')->delete();
            DB::purge('race');
        }
    }
}
