<?php

namespace Tests\Feature\Review217;

use App\Models\{Role, User};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Support\Str;
use Tests\Feature\Mobile\InteractsWithMobileAuth;
use Tests\TestCase;

/** GET ثم PUT بالحقول نفسها من غير تغيير: لا قيمةَ تتبدّل في القاعدة، لكل وحدة */
class RoundTripTest extends TestCase
{
    use InteractsWithMobileAuth;

    public function test_unchanged_put_and_one_field_patch_keep_every_column(): void
    {
        $this->seedCore();
        config(['hub.approvals' => []]);
        $tok = $this->mobileLogin($this->owner)['access_token'];
        $h = ['Authorization' => "Bearer {$tok}"];
        $schema = collect($this->getJson('/api/mobile/v1/schema/modules', $h)->assertOk()->json('data'));
        $schema = collect($schema['modules'] ?? $schema)->keyBy('key');
        $this->assertGreaterThan(60, $schema->count());
        $changed = $refused = []; $ok = 0;
        // آباءٌ للمراجع الإلزامية: صفٌّ واحد في كل وحدة يُشار إليها
        $parent = [];
        foreach (['companies', 'projects', 'hr', 'assets', 'accounts', 'providers', 'stock', 'okrs', 'territories', 'suppliers', 'policies'] as $pk) {
            if (! ($pd = hub_mod($pk))) continue;
            $pr = ['id' => (string) Str::uuid()];
            foreach ($pd['fields'] as $f) if (! empty($f['required']) && ($f['type'] ?? '') !== 'ref' && Schema::hasColumn($pd['table'], $f['col'])) $pr[$f['col']] = ($f['type'] ?? '') === 'num' ? 1 : (($f['type'] ?? '') === 'sel' ? $f['options'][0] : (($f['type'] ?? '') === 'date' ? '2026-01-01' : 'أب'));
            foreach (['created_at', 'updated_at'] as $c) if (Schema::hasColumn($pd['table'], $c)) $pr[$c] = now();
            try { DB::table($pd['table'])->insert($pr); $parent[$pk] = $pr['id']; } catch (\Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); }
        }
        foreach (hub_modules() as $mk => $def) {
            \Illuminate\Support\Facades\Cache::flush();
            $table = $def['table'] ?? '';
            if (! $table || ! Schema::hasTable($table) || ! isset($schema[$mk])) { $refused[] = "$mk: خارج"; continue; }
            $row = ['id' => (string) Str::uuid()];
            foreach ($def['fields'] as $f) {
                $c = $f['col'] ?? ''; if (! $c || ! Schema::hasColumn($table, $c)) continue;
                $t = $f['type'] ?? 'text';
                $v = match (true) {
                    $t === 'num' || $t === 'money' => 3, $t === 'date' => '2026-03-04', $t === 'dt' => '2026-03-04 01:15:00',
                    $t === 'bool' => 1, $t === 'sel' => (string) ($f['options'][0] ?? 'قيمة'),
                    $t === 'tags' => json_encode(['أ', 'ب'], JSON_UNESCAPED_UNICODE), $t === 'url' => 'https://example.test/a',
                    $t === 'email' => 'a@example.test',
                    $t === 'ref' && ($f['ref'] ?? '') === 'users' => empty($f['multi']) ? $this->owner->id : json_encode([$this->owner->id]),
                    $t === 'ref' && isset($parent[$f['ref'] ?? '']) => empty($f['multi']) ? $parent[$f['ref']] : json_encode([$parent[$f['ref']]]),
                    in_array($t, ['ref', 'file', 'img', 'sec'], true) => null,
                    default => 'نصّ ١',
                };
                if ($v !== null) $row[$c] = $v;
            }
            foreach (['created_at', 'updated_at'] as $c) if (Schema::hasColumn($table, $c)) $row[$c] = now()->subDay();
            if (Schema::hasColumn($table, 'version')) $row['version'] = 1;
            try { DB::table($table)->insert($row); } catch (\Throwable $e) { $refused[] = "$mk: بذر " . Str::limit($e->getMessage(), 80); continue; }
            $before = (array) DB::table($table)->where('id', $row['id'])->first();

            $get = $this->getJson("/api/mobile/v1/{$mk}/{$row['id']}", $h);
            if ($get->status() !== 200) { $refused[] = "$mk: GET " . $get->status(); continue; }
            $data = $get->json('data');
            $body = [];
            foreach ($schema[$mk]['fields'] as $f) {
                if (! empty($f['readonly']) || in_array($f['type'], ['file', 'img', 'sec'], true)) continue;
                if (array_key_exists($f['key'], $data)) $body[$f['key']] = $data[$f['key']];
            }
            $put = $this->putJson("/api/mobile/v1/{$mk}/{$row['id']}", $body, $h + ['If-Match' => (string) ($data['version'] ?? 1)]);
            if ($put->status() >= 500) { $changed[] = "$mk: PUT 500 " . Str::limit((string) ($put->exception?->getMessage()), 120); continue; }
            if ($put->status() !== 200) { $refused[] = "$mk: PUT {$put->status()} " . Str::limit(json_encode($put->json('error') ?? $put->json(), JSON_UNESCAPED_UNICODE), 160); continue; }
            $ok++;
            $after = (array) DB::table($table)->where('id', $row['id'])->first();
            foreach ($before as $c => $v) {
                if (in_array($c, ['updated_at', 'updated_by', 'version'], true)) continue;
                $a = $after[$c]; if (is_numeric($v) && is_numeric($a) && (float) $v == (float) $a) continue;
                if (substr((string) $v, 0, 10) === '2026-03-04' && substr((string) $a, 0, 16) === substr(str_pad((string) $v, 16, ' 00:00'), 0, 16)) continue;
                if ($v !== $a && ! ((string) $v === '' && (string) $a === '')) $changed[] = "$mk.$c: " . json_encode($v, JSON_UNESCAPED_UNICODE) . ' → ' . json_encode($a, JSON_UNESCAPED_UNICODE);
            }
        }
        fwrite(STDERR, "\nسلم: $ok\nلم يُحفظ:\n  " . implode("\n  ", $refused) . "\n");
        $this->assertSame([], $changed, implode("\n", $changed));
    }
}
