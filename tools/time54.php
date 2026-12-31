<?php
// قياس الاستعادة على قاعدة كبيرة: php time54.php <repo> <phase>
$repo = $argv[1]; $phase = $argv[2];
chdir($repo); require $repo . '/vendor/autoload.php';
$app = require $repo . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\{DB, Artisan, Schema};
use Illuminate\Support\Str;
DB::connection()->disableQueryLog();
if ($phase === 'fill') {
    Artisan::call('migrate', ['--force' => true]);
    Artisan::call('db:seed', ['--class' => 'Database\\Seeders\\CoreSeeder', '--force' => true]);
    $now = now();
    $chunk = function (string $t, int $n, callable $row) { $b = []; for ($i = 0; $i < $n; $i++) { $b[] = $row($i); if (count($b) === 500) { DB::table($t)->insert($b); $b = []; } } if ($b) DB::table($t)->insert($b); echo "$t $n\n"; };
    $emp = []; $chunk('employees', 400, function ($i) use (&$emp, $now) { $emp[] = $id = (string) Str::uuid(); return ['id' => $id, 'name' => "موظف $i", 'status' => 'نشط', 'created_at' => $now, 'updated_at' => $now, 'version' => 1]; });
    $chunk('attendance', 100000, function ($i) use ($emp, $now) { $d = date('Y-m-d', strtotime('2026-01-01') + intdiv($i, 400) * 86400); return ['id' => (string) Str::uuid(), 'emp_id' => $emp[$i % 400], 'date' => $d, 'day_key' => $d, 'time_in' => '08:00', 'status' => 'حاضر', 'created_at' => $now, 'updated_at' => $now, 'version' => 1]; });
    $chunk('fin_documents', 20000, fn ($i) => ['id' => (string) Str::uuid(), 'doc_no' => 'INV-2026-' . str_pad((string) $i, 6, '0', STR_PAD_LEFT), 'kind' => 'فاتورة مبيعات', 'state' => 'معتمدة', 'total' => 100, 'currency' => 'KWD', 'created_at' => $now, 'updated_at' => $now, 'version' => 1]);
    $chunk('audits', 100000, fn ($i) => ['action' => 'تعديل', 'module' => 'projects', 'name' => "سجل $i", 'created_at' => $now]);
    $chunk('metric_points', 100000, fn ($i) => ['id' => (string) Str::uuid(), 'module' => 'servers', 'record_id' => $emp[$i % 400], 'metric' => 'cpu', 'value' => $i % 100, 'at' => $now->copy()->subMinutes(intdiv($i, 400) * 5)]);
}
if ($phase === 'backup') { $t = microtime(true); Artisan::call('hub:backup'); echo Artisan::output(), round(microtime(true) - $t, 1), " ث\n"; $f = glob(storage_path('app/backups/hub-*.json')); usort($f, fn ($a, $b) => filemtime($b) <=> filemtime($a)); rename($f[0], '/tmp/w/time54.json'); }
if ($phase === 'import') { $t = microtime(true); $c = Artisan::call('hub:import', ['file' => '/tmp/w/time54.json']); echo "exit $c ", round(microtime(true) - $t, 1), " ث · ذروة ", round(memory_get_peak_usage(true) / 1048576), " م.ب\n"; echo implode("\n", array_slice(explode("\n", trim(Artisan::output())), -6)), "\n"; }
