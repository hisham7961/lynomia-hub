<?php

namespace Tests\Feature\Review34;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** عاملان حقيقيّان معاً على مسارٍ ورابطٍ بلا قرار: كلُّ شيءٍ يخرج مرّةً، ولا يقف شيء */
class SecondLookRaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_workers_send_flow_messages_and_webhooks_once_and_hold_nothing(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('يحتاج خادمَ قاعدة');
        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        [$f, $h, $ids, $del] = [(string) Str::uuid(), (string) Str::uuid(), [], []];
        try {
            $db->table('flows')->insert(['id' => $f, 'name' => 'سباق', 'module' => 'companies', 'event' => 'created', 'enabled' => 1, 'actions' => json_encode([['type' => 'mail', 'to_email' => 'p@outside.test', 'text' => 'x']]), 'created_at' => now(), 'updated_at' => now()]);
            $db->table('webhooks')->insert(['id' => $h, 'name' => 'سباق', 'url' => 'https://93.184.216.34/in', 'events' => '*', 'secret' => encrypt('s'), 'active' => 1, 'created_at' => now(), 'updated_at' => now()]);
            foreach (range(1, 40) as $i) {
                $db->table('outbox')->insert(['id' => $ids[] = (string) Str::uuid(), 'kind' => 'flow', 'channel' => 'mail', 'target' => 'p@outside.test', 'text' => "race {$i}", 'state' => 'queued', 'created_at' => now()->subMinute()]);
                $db->table('webhook_deliveries')->insert(['id' => $del[] = (string) Str::uuid(), 'webhook_id' => $h, 'event' => 'clients.created', 'event_id' => "r{$i}", 'payload' => json_encode(['n' => $i]), 'state' => 'queued', 'created_at' => now()->subMinute()]);
            }
            $at = microtime(true) + 4;
            $ps = [];
            foreach ([1, 2] as $_) {
                $p = proc_open([PHP_BINARY, __DIR__ . '/two_workers.php', (string) $at], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $io, base_path(), array_filter(getenv(), 'is_string'));
                $ps[] = [$p, $io];
            }
            $out = [];
            foreach ($ps as [$p, $io]) {
                $raw = (string) stream_get_contents($io[1]);
                $err = (string) stream_get_contents($io[2]);
                proc_close($p);
                $this->assertIsArray($got = json_decode($raw, true), $raw . $err);
                fwrite(STDERR, "\nworker: " . count($got));
                $out = [...$out, ...$got];
            }
            $this->assertSame([80, 80], [count($out), count(array_unique($out))]);
            $this->assertSame([40, 40], [$db->table('outbox')->whereIn('id', $ids)->where('state', 'sent')->count(), $db->table('webhook_deliveries')->whereIn('id', $del)->where('state', 'sent')->count()]);
        } finally {
            $refs = $db->table('outbox')->whereIn('id', $ids)->pluck('outward_id')->filter()->all();
            $db->table('outbox')->whereIn('id', $ids)->delete();
            $db->table('webhook_deliveries')->whereIn('id', $del)->delete();
            $db->table('flows')->where('id', $f)->delete();
            $db->table('webhooks')->where('id', $h)->delete();
            $db->table('outward_decisions')->where(fn ($q) => $q->whereIn('id', $refs)->orWhereIn('subject_id', [$f, $h]))->delete();
            $db->table('settings')->where('key', 'like', 'heartbeat.outbox%')->delete();
            DB::purge('race');
        }
    }
}
