<?php
// php uniq.php <repo> : الفهارسُ الفريدة في كلِّ جدولٍ تستعيده النسخة
chdir($argv[1]); require 'vendor/autoload.php';
$app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Schema;
$raw = (new ReflectionClass(App\Console\Commands\HubBackup::class))->getConstant('RAW_TABLES');
$mods = [];
foreach (config('hub.modules') as $k => $d) if (! empty($d['table'])) $mods[$d['table']] = $k;
$mods += ['roles' => 'roles'];
foreach ([...array_keys($mods), ...$raw] as $t) {
    if (! Schema::hasTable($t)) { echo "$t: missing\n"; continue; }
    $u = [];
    foreach (Schema::getIndexes($t) as $i) if ($i['unique'] && ! $i['primary']) $u[] = '(' . implode(',', $i['columns']) . ')';
    $pk = collect(Schema::getIndexes($t))->firstWhere('primary', true);
    $c = collect(Schema::getColumns($t))->firstWhere('name', 'id');
    if ($u || ! $c || implode(',', $pk['columns'] ?? []) !== 'id') echo str_pad(($mods[$t] ?? 'RAW') . ' ' . $t, 46), implode(' ', $u), '  pk=', implode(',', $pk['columns'] ?? ['?']), ' id=', $c['type_name'] ?? '-', "\n";
}
