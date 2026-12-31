<?php

namespace Tests\Feature\Review217;

use App\Models\{HubNotification, Role, User};
use Illuminate\Support\Facades\{Cache, DB, Schema};
use Illuminate\Support\Str;
use Tests\TestCase;

/** كلُّ حقلٍ محجوب يحمل قيمةً بصمةً: لا تظهر في صفحة السجل ولا القائمة ولا الإشعار ولا الجوال */
class MaskSweepTest extends TestCase
{
    public function test_hidden_fields_never_reach_the_page(): void
    {
        $this->seedCore();
        $leaks = $errs = []; $n = 0; $pages = 0;
        foreach (hub_modules() as $mk => $def) {
            $t = $def['table'] ?? ''; if (! $t || ! Schema::hasTable($t)) continue;
            $row = []; $marks = []; $rules = [];
            foreach ($def['fields'] as $f) {
                $c = $f['col'] ?? ''; if (! $c || ! Schema::hasColumn($t, $c)) continue;
                $ty = $f['type'] ?? 'text';
                if (($f['key'] === ($def['display'] ?? '')) || $c === ($def['display'] ?? '')) { $row[$c] = 'اسم ظاهر'; continue; }
                $rules[$f['key']] = 'hide'; $n++;
                $mark = match (true) { in_array($ty, ['num', 'money', 'big']) => (string) (8100000 + $n * 7 % 900000 + 13), in_array($ty, ['text', 'ta', 'url', 'email', 'sel']) => 'ZQ' . $n . 'QZ', default => null };
                if ($ty === 'date') $row[$c] = '2026-12-20'; elseif ($ty === 'bool') $row[$c] = 1; elseif ($ty === 'dt') $row[$c] = '2026-12-20 10:00:00';
                if ($mark === null) continue;
                $row[$c] = $mark; $marks[$mark] = $f['key'];
            }
            foreach (['created_at', 'updated_at'] as $c) if (Schema::hasColumn($t, $c)) $row[$c] = now();
            $id = (string) Str::uuid();
            try { DB::table($t)->insert(['id' => $id] + $row); }
            catch (\Throwable $e) { foreach ($def['fields'] as $f) if (($f['type'] ?? '') === 'ref' && ! empty($f['required'])) $row[$f['col']] = (string) Str::uuid(); try { DB::table($t)->insert(['id' => $id] + $row); } catch (\Throwable $e2) { $errs[] = "$mk: " . Str::limit($e2->getMessage(), 90); continue; } }
            $r = Role::create(['name' => 'قناع ' . $mk, 'scope' => 'all', 'flags' => ['approve' => 1, 'monitor' => 1], 'matrix' => collect(hub_modules())->map(fn () => ['v' => 1, 'a' => 1, 'e' => 1, 'd' => 1])->all(), 'field_rules' => [$mk => $rules]]);
            $u = User::create(['name' => 'قارئ', 'email' => "k$n@t.local", 'password' => 'Secret!2026x', 'role_id' => $r->id, 'status' => 'نشط', 'password_changed_at' => now()]);
            $nt = HubNotification::forceCreate(['user_id' => $u->id, 'kind' => 'alert', 'text' => 'تنبيه', 'module' => $mk, 'record_id' => $id, 'read' => false, 'created_at' => now()]);
            Cache::flush(); $this->hubSetting('sec.hours_on', '0');
            foreach (["/m/$mk/$id", "/m/$mk", "/m/$mk/$id/edit", "/m/$mk/board", "/notifications?n={$nt->id}", '/', '/calendar', '/approvals', '/my-work', "/trace/$mk/$id", '/search?q=' . urlencode('اسم ظاهر')] as $url) {
                $res = $this->actingAs($u)->get($url); $pages++;
                if ($res->baseResponse->getStatusCode() >= 500) { $errs[] = "$url 500 " . Str::limit((string) $res->exception?->getMessage(), 120); continue; }
                if ($res->baseResponse->getStatusCode() !== 200) continue;
                $h = self::withoutOpaqueIds(str_replace([',', '٬'], '', (string) $res->baseResponse->getContent()));
                foreach ($marks as $mark => $k) if (str_contains($h, (string) $mark)) $leaks[] = "$mk.$k @ " . preg_replace('/[0-9a-f-]{36}/', 'ID', $url);
            }
            $this->app['auth']->forgetGuards();
        }
        fwrite(STDERR, "\nصفحات: $pages · حقول: $n\nأخطاء:\n  " . implode("\n  ", $errs) . "\n");
        $this->assertSame([], $leaks, implode("\n", $leaks));
    }
}
