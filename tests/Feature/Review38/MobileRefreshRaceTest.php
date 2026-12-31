<?php

namespace Tests\Feature\Review38;

use App\Models\MobileInstallation;
use App\Models\MobileSession;
use App\Models\User;
use App\Support\Mobile\MobileSessionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** طلبان حقيقيّان باتصالين على MariaDB */
class MobileRefreshRaceTest extends TestCase
{
    private const ROUNDS = 60;

    /** @param \Closure(User,MobileInstallation):array{0:array,1:array,2:string} $make */
    private function race(\Closure $make, int $most): void
    {
        if (DB::getDriverName() !== 'mysql') $this->markTestSkipped('يحتاج خادمَ قاعدة');
        $was = config('database.default');
        config(['database.connections.race' => config('database.connections.' . $was)]);
        DB::setDefaultConnection('race');
        $db = DB::connection('race');
        $head = $db->table('audit_chain')->where('id', 1)->value('head');
        $tag = 'race-' . Str::lower(Str::random(8));
        $rid = (string) Str::uuid();
        $db->table('roles')->insert(['id' => $rid, 'name' => $tag, 'is_owner' => true, 'scope' => 'all', 'flags' => '{}', 'matrix' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $users = [];
        $pw = bcrypt('Secret!2026x');
        try {
            [$one, $two, $families] = [[], [], []];
            for ($i = 0; $i < self::ROUNDS; $i++) {
                $users[] = $uid = (string) Str::uuid();
                $db->table('users')->insert(['id' => $uid, 'name' => $tag, 'email' => "$tag$i@test.local", 'password' => $pw, 'role_id' => $rid, 'status' => 'نشط', 'created_at' => now(), 'updated_at' => now()]);
                $inst = MobileInstallation::create(['user_id' => $uid, 'installation_uuid' => (string) Str::uuid(), 'platform' => 'ios']);
                [$one[], $two[], $families[]] = $make(User::find($uid), $inst);
            }
            $at = microtime(true) + 4;
            $procs = [];
            foreach ([$one, $two] as $late => $list) {
                file_put_contents($f = tempnam(sys_get_temp_dir(), 'rv38'), json_encode($list));
                $p = proc_open([PHP_BINARY, base_path('tests/Support/review38_worker.php'), (string) $at, $f, (string) $late], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, base_path(), array_filter(getenv(), 'is_string'));
                $procs[] = [$p, $pipes, $f];
            }
            $said = [];
            foreach ($procs as [$p, $pipes, $f]) {
                $raw = stream_get_contents($pipes[1]);
                proc_close($p);
                unlink($f);
                $this->assertIsArray($said[] = json_decode((string) $raw, true), mb_substr((string) $raw, 0, 800));
            }
            $live = array_map(fn ($f) => MobileSession::where('family_id', $f)->whereNull('revoked_at')->count(), $families);
            $bad = array_values(array_filter([...$said[0], ...$said[1]], fn ($x) => $x[0] >= 500));
            $codes = json_encode([array_count_values(array_column($said[0], 0)), array_count_values(array_column($said[1], 0)), 'live' => array_count_values($live)]);
            fwrite(STDERR, "\n" . $this->name() . ' ' . $codes . "\n");
            $this->assertCount(0, $bad, count($bad) . ' ' . $codes . ' ' . ($bad[0][1] ?? ''));
            $this->assertLessThanOrEqual($most, max($live), $codes);
        } finally {
            foreach (['mobile_sessions', 'mobile_installations', 'notifications_hub', 'audits'] as $t) $db->table($t)->whereIn('user_id', $users)->delete();
            $db->table('audit_chain')->where('id', 1)->update(['head' => $head]);
            $db->table('users')->whereIn('id', $users)->delete();
            $db->table('roles')->where('id', $rid)->delete();
            DB::setDefaultConnection($was);
            DB::purge('race');
        }
    }

    private static function refresh(string $t): array
    {
        return ['/api/mobile/v1/auth/refresh', null, ['refresh_token' => $t]];
    }

    public function test_the_same_token_twice_at_once(): void
    {
        $this->race(function ($u, $i) {
            [$s, , $r] = MobileSessionService::mint($u, $i);

            return [self::refresh($r), self::refresh($r), $s->family_id];
        }, 1);
    }

    public function test_the_old_token_and_the_new_one_at_once(): void
    {
        $this->race(function ($u, $i) {
            [$s, , $r] = MobileSessionService::mint($u, $i);
            $b = MobileSessionService::rotate($r);

            return [self::refresh($r), self::refresh($b['refresh']), $s->family_id];
        }, 1);
    }

    public function test_refresh_and_logout_of_all_at_once(): void
    {
        $this->race(function ($u, $i) {
            [$s, $a, $r] = MobileSessionService::mint($u, $i);

            return [self::refresh($r), ['/api/mobile/v1/auth/logout-all', $a, []], $s->family_id];
        }, 1);
    }

    public function test_refresh_and_logout_at_once(): void
    {
        $this->race(function ($u, $i) {
            [$s, $a, $r] = MobileSessionService::mint($u, $i);

            return [self::refresh($r), ['/api/mobile/v1/auth/logout', $a, []], $s->family_id];
        }, 1);
    }

    public function test_the_same_token_and_secret_twice_at_once(): void
    {
        $this->race(function ($u, $i) {
            [$s, , $r] = MobileSessionService::mint($u, $i);
            $q = self::refresh($r);
            $q[2]['attempt'] = Str::random(40);

            return [$q, $q, $s->family_id];
        }, 1);
    }

    public function test_refresh_and_suspension_at_once(): void
    {
        $this->race(function ($u, $i) {
            [$s, , $r] = MobileSessionService::mint($u, $i);

            return [self::refresh($r), ['@suspend', $u->id, []], $s->family_id];
        }, 0);
    }

    /** الهاتفُ يُسلَّم لشخصٍ آخر وصاحبُه السابقُ يدوّر */
    public function test_refresh_and_handover_at_once(): void
    {
        $prev = null;
        $this->race(function ($u, $i) use (&$prev) {
            [$s, , $r] = MobileSessionService::mint($u, $i);
            $by = $prev ?? $u;
            $prev = $u;

            return [self::refresh($r), ['/api/mobile/v1/auth/login', null, ['email' => $by->email, 'password' => 'Secret!2026x', 'installation_uuid' => $i->installation_uuid, 'platform' => 'ios', 'device_model' => 'x', 'os_version' => '1', 'app_version' => '1']], $by->is($u) ? (string) Str::uuid() : $s->family_id];
        }, 0);
    }
}
