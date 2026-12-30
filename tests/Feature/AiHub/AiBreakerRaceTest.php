<?php

namespace Tests\Feature\AiHub;

use App\Support\Ai\Gateway\AiBreaker;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** سباقٌ حقيقيٌّ بأربع عمليات على MySQL: أربعةُ إخفاقاتٍ في اللحظة نفسِها تُعدّ أربعة، وأربعةٌ يطلبون التجربةَ ينالها واحد */
class AiBreakerRaceTest extends TestCase
{
    private const ROUNDS = 10;

    public function test_أربعُ_عملياتٍ_معاً(): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('السباقُ بين عمليتين يحتاج خادمَ قاعدة');

        config(['database.connections.race' => config('database.connections.' . config('database.default'))]);
        $db = DB::connection('race');
        $head = $db->table('audit_chain')->where('id', 1)->value('head');
        try {
            $at = microtime(true) + 3;
            $procs = [];
            for ($w = 0; $w < AiBreaker::FAILURES; $w++) {
                $p = proc_open([PHP_BINARY, base_path('tests/Support/breaker_worker.php'), (string) $at, (string) self::ROUNDS, $w === 0 ? '1' : ''],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), array_filter(getenv(), 'is_string'));
                $procs[] = [$p, $pipes];
            }
            $sum = ['opened' => 0, 'passed' => 0];
            foreach ($procs as [$p, $pipes]) {
                $said = stream_get_contents($pipes[1]);
                $err = stream_get_contents($pipes[2]);
                $this->assertSame(0, proc_close($p), 'سقطت عمليةٌ: ' . mb_substr($said . $err, 0, 1500));
                foreach ((array) json_decode((string) $said, true) as $k => $v) $sum[$k] += $v;
            }
            $this->assertSame(self::ROUNDS, $sum['opened'], 'إخفاقٌ ضاع بين عمليتين فلم يتوقّف الإرسال');
            $this->assertSame(self::ROUNDS, $sum['passed'], 'أكثرُ من تجربةٍ معاً، أو لا تجربة');
            $this->assertSame(self::ROUNDS, $db->table('audits')->where('action', AiBreaker::OPENED)->count(), 'قيدُ توقّفٍ لكلِّ توقّف');
        } finally {
            $db->table('ai_breakers')->delete();
            // ورأسُ السلسلة يعود مع قيودها، وإلا انكسر فحصُها في كلِّ اختبارٍ بعده
            $db->table('audits')->where('action', AiBreaker::OPENED)->delete();
            $db->table('audit_chain')->where('id', 1)->update(['head' => $head]);
            DB::purge('race');
        }
    }
}
