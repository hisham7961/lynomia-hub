<?php

namespace Tests\Feature\Research;

use App\Support\Ai\Sources\SiteReader;
use App\Support\Platform\SchemaCache;
use App\Support\Research\Way\Door;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** (C-049) بابُ القراءة الخارجيّة: كلُّ قفزةٍ تُفحص، والتنزيلُ يُقطع عند السقف، ولكلِّ زيارةٍ سطر */
class DoorTest extends TestCase
{
    private function visit(string $url, ?\Closure $host = null, int $max = 1000): array
    {
        return Door::get($url, 'test', 'Test/1.0', $max, 5, 3, $host);
    }

    /** خادمٌ حقيقيٌّ على هذا الجهاز يرسل 50MB، ويكتب كم خرج منه قبل أن يُقطع */
    public function test_a_50mb_page_is_cut_while_it_downloads(): void
    {
        $dir = sys_get_temp_dir() . '/door-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/r.php', '<?php ignore_user_abort(true); set_time_limit(20); header("Content-Type: text/html"); $c = str_repeat("a", 65536);'
            . 'for ($i = 1; $i <= 800; $i++) { echo $c; @ob_flush(); flush(); if (connection_aborted()) break; file_put_contents(__DIR__ . "/sent", (string) ($i * 65536)); }');
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr((string) stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        $p = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/r.php'], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        try {
            for ($i = 0; $i < 50 && ! ($up = @fsockopen('127.0.0.1', $port)); $i++) usleep(100000);
            if ($up) fclose($up);
            $this->hubSetting('monitor.allow_private', '1');
            $r = $this->visit('http://127.0.0.1:' . $port . '/', null, SiteReader::MAX_BYTES);
            usleep(300000);
            $this->assertTrue($r['ok'], (string) $r['error']);
            $this->assertTrue($r['cut']);
            $this->assertSame(SiteReader::MAX_BYTES, strlen($r['body']));
            $this->assertLessThan(20 * 1024 * 1024, (int) file_get_contents($dir . '/sent'), 'لم يخرج الباقي من الخادم أصلاً');
            $this->assertSame('CUT', DB::table(Door::TABLE)->value('result'));
        } finally {
            proc_terminate($p);
            proc_close($p);
            array_map('unlink', (array) glob($dir . '/*'));
            rmdir($dir);
        }
    }

    public function test_an_inside_address_is_refused_at_whichever_hop_it_appears(): void
    {
        $this->app->instance('hub.dns', fn (string $h) => str_starts_with($h, 'in.') ? ['10.0.0.7'] : ['93.184.216.34']);
        foreach (['http://169.254.169.254/latest', 'http://in.example.com/', 'http://[::1]/', 'http://127.0.0.1:6379/'] as $inside) {
            foreach ([0, 1, 2, 3] as $at) {
                Http::swap(new \Illuminate\Http\Client\Factory);
                $n = 0;
                Http::fake(function () use (&$n, $at, $inside) {
                    return Http::response('', 302, ['Location' => ++$n >= $at ? $inside : 'https://out.example.com/' . $n]);
                });
                $r = $this->visit($at === 0 ? $inside : 'https://out.example.com/');
                $this->assertSame([false, 'OUTBOUND_BLOCKED', ''], [$r['ok'], $r['error'], $r['body']], $inside . ' @' . $at);
                $this->assertSame($at, $n, 'لم يُطلب العنوانُ الداخليّ');
            }
        }
        $this->assertSame(16, DB::table(Door::TABLE)->where('result', 'OUTBOUND_BLOCKED')->count(), 'والمردودةُ لها سطرُها');
    }

    public function test_every_visit_leaves_one_row_without_the_secrets_of_its_link(): void
    {
        Http::fake(['out.example.com/a*' => Http::response('', 301, ['Location' => '/b?token=SECRET-2']), 'out.example.com/b*' => Http::response(str_repeat('x', 300), 200, ['Content-Type' => 'text/html']),
            'out.example.com/z*' => Http::response('gz', 200, ['Content-Encoding' => 'gzip', 'Content-Type' => 'text/html']), '*' => Http::response('no', 404)]);
        $this->assertSame(300, strlen($this->visit('https://me:SECRET-1@out.example.com/a?key=SECRET-3')['body']));
        $this->assertSame('COMPRESSED', $this->visit('https://out.example.com/z')['error'], 'ضغطٌ لم يُطلب لا يُفتح');
        $none = $this->visit('https://out.example.com/none');
        $this->assertSame(['HTTP_404', ''], [$none['error'], $none['body']]);
        $this->assertSame(100, strlen($this->visit('https://out.example.com/b', null, 100)['body']));

        $rows = DB::table(Door::TABLE)->get()->keyBy(fn ($r) => $r->url . $r->result);
        $this->assertCount(4, $rows);
        $first = $rows['https://out.example.com/a?…OK'];
        $this->assertSame([1, 'https://out.example.com/b?…', 200, 300, 'test'], [(int) $first->hops, $first->final_url, (int) $first->http_status, (int) $first->bytes, $first->purpose]);
        $this->assertArrayHasKey('https://out.example.com/bCUT', $rows);
        $this->assertStringNotContainsString('SECRET', (string) json_encode($rows));

        DB::table(Door::TABLE)->where('id', $first->id)->update(['created_at' => now()->subDays(Door::KEEP_DAYS + 1)]);
        $this->assertSame(1, Door::prune());
    }

    /** قراءةُ موقع المشروع من هذا الباب، والشيفرةُ قبل الهجرة تقرأ بلا سطر */
    public function test_the_site_reader_uses_the_door_even_before_migrating(): void
    {
        Http::fake(['*/robots.txt' => Http::response('', 404), '*' => Http::response('<html><title>س</title><body>مرحبا</body></html>', 200, ['Content-Type' => 'text/html'])]);
        $this->assertSame('ok', SiteReader::read('https://site.example.com')['status']);
        $this->assertSame(['project_robots', 'project_site'], DB::table(Door::TABLE)->orderBy('purpose')->pluck('purpose')->all());

        (require database_path('migrations/2027_01_10_000104_create_outside_visits_table.php'))->down();
        SchemaCache::flush();
        $this->assertSame('ok', SiteReader::read('https://site.example.com')['status']);
        $this->assertSame(0, Door::prune());
    }
}
