<?php
// أعمدةُ الفهارس الفريدة: النوعُ وهل يقبل الفراغ، وهل في الجدول deleted_at
chdir($argv[1]); require 'vendor/autoload.php';
$app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'mysql', 'database.connections.mysql.database' => $argv[2], 'database.connections.mysql.username' => 'root', 'database.connections.mysql.password' => '', 'database.connections.mysql.unix_socket' => '/run/mysqld/mysqld.sock']);
use Illuminate\Support\Facades\Schema;
$raw = (new ReflectionClass(App\Console\Commands\HubBackup::class))->getConstant('RAW_TABLES');
$mods = [];
foreach (config('hub.modules') as $k => $d) if (! empty($d['table'])) $mods[$d['table']] = $k;
foreach (array_unique([...array_keys($mods), ...$raw]) as $t) {
    if (! Schema::hasTable($t)) continue;
    $cols = collect(Schema::getColumns($t))->keyBy('name');
    foreach (Schema::getIndexes($t) as $i) {
        if (! $i['unique'] || $i['primary']) continue;
        $d = implode(', ', array_map(fn ($c) => $c . ':' . $cols[$c]['type'] . ($cols[$c]['nullable'] ? '?' : ''), $i['columns']));
        echo str_pad(($mods[$t] ?? 'RAW') . ' ' . $t, 44), isset($cols['deleted_at']) ? 'SD ' : '   ', $d, "\n";
    }
}
