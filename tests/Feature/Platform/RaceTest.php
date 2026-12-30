<?php

namespace Tests\Feature\Platform;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * **سباقٌ حقيقيٌّ بأربع عمليات** على MySQL: كلُّ عمليةٍ ترفع التنبيهَ نفسَه وتفتح المعالجةَ نفسَها في اللحظة
 * نفسِها. (SQLite في الذاكرة لا يشترك فيه اتصالان، فنظيرُه المُحاكى في AlertFindingsTest وTaskOriginTest.)
 */
class RaceTest extends TestCase
{
    private const WORKERS = 4;
    private const ROUNDS = 12;

    public function test_concurrent_processes_raise_and_open_once(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('السباقُ بين عمليتين يحتاج خادمَ قاعدة');

        // اتصالٌ ثانٍ خارج معاملة الاختبار: ما يكتبه تراه العمليات، ويُمحى في النهاية بيده
        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        $head = $db->table('audit_chain')->where('id', 1)->value('head');
        $tag = 'race-' . Str::lower(Str::random(8));
        [$rid, $uid] = [(string) Str::uuid(), (string) Str::uuid()];
        $db->table('roles')->insert(['id' => $rid, 'name' => $tag, 'is_owner' => false, 'scope' => 'all',
            'flags' => '{}', 'matrix' => json_encode(['tasks' => ['v' => 1, 'a' => 1]]), 'created_at' => now(), 'updated_at' => now()]);
        $db->table('users')->insert(['id' => $uid, 'name' => $tag, 'email' => $tag . '@test.local', 'password' => 'x',
            'role_id' => $rid, 'status' => 'نشط', 'created_at' => now(), 'updated_at' => now()]);

        try {
            $env = array_filter(getenv(), 'is_string');
            $at = microtime(true) + 3;
            $procs = [];
            for ($w = 0; $w < self::WORKERS; $w++) {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/race_worker.php'), (string) $at, $uid, (string) self::ROUNDS, $tag],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $env);
                $procs[] = [$p, $pipes];
            }
            $sum = ['raised' => 0, 'created' => 0];
            foreach ($procs as [$p, $pipes]) {
                $said = stream_get_contents($pipes[1]);
                $err = stream_get_contents($pipes[2]);
                $this->assertSame(0, proc_close($p), 'سقطت عمليةٌ: ' . mb_substr($said . $err, 0, 1500));
                foreach ((array) json_decode((string) $said, true) as $k => $v) $sum[$k] += $v;
            }

            $alerts = $db->table('alert_instances')->where('dedup_key', 'LIKE', $tag . ':%')->get();
            $this->assertCount(self::ROUNDS, $alerts, 'أكثرُ من صفٍّ لمفتاحٍ واحد');
            $this->assertSame([self::WORKERS], $alerts->pluck('count')->map(fn ($c) => (int) $c)->unique()->values()->all(),
                'رفعٌ ضاع بين عمليتين');
            $this->assertSame(self::ROUNDS, $db->table('notifications_hub')->where('user_id', $uid)->where('kind', 'alert')->count(),
                'أُبلغ الشخصُ مرّتين عن وقوعٍ واحد');
            $this->assertSame(self::ROUNDS, $db->table('tasks')->where('created_by', $uid)->orWhere('title', 'LIKE', '%سباق%')->count(),
                'مهمّتان لنتيجةٍ واحدة');
            $this->assertSame(['raised' => self::ROUNDS, 'created' => self::ROUNDS], $sum);
        } finally {
            $tasks = $db->table('remediation_links')->where('origin_key', 'LIKE', $tag . ':%')->pluck('task_id')->filter()->all();
            $db->table('alert_instances')->where('dedup_key', 'LIKE', $tag . ':%')->delete();
            $db->table('remediation_links')->where('origin_key', 'LIKE', $tag . ':%')->delete();
            $db->table('notifications_hub')->where('user_id', $uid)->delete();
            $db->table('record_versions')->whereIn('record_id', $tasks ?: ['-'])->delete();
            $db->table('tasks')->whereIn('id', $tasks ?: ['-'])->delete();
            // ورأسُ السلسلة يعود معها — وإلا انكسر فحصُ السلسلة في كلِّ اختبارٍ بعده
            $db->table('audits')->where('user_id', $uid)->delete();
            $db->table('audit_chain')->where('id', 1)->update(['head' => $head]);
            $db->table('users')->where('id', $uid)->delete();
            $db->table('roles')->where('id', $rid)->delete();
            DB::purge('race');
        }
    }
}
