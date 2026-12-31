<?php
// php intids.php <repo> : جداولُ النسخة ذاتُ المعرّف الرقميّ، والأعمدةُ الرقميةُ المنتهية بـ_id في القاعدة كلِّها (قد تشير إليها)
chdir($argv[1]); require 'vendor/autoload.php';
$app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Schema;
$raw = (new ReflectionClass(App\Console\Commands\HubBackup::class))->getConstant('RAW_TABLES');
foreach ($raw as $t) {
    if (! Schema::hasTable($t)) continue;
    $c = collect(Schema::getColumns($t))->firstWhere('name', 'id');
    if ($c && str_contains($c['type_name'], 'int')) {
        $u = array_map(fn ($i) => '(' . implode(',', $i['columns']) . ')', array_filter(Schema::getIndexes($t), fn ($i) => $i['unique'] && ! $i['primary']));
        echo 'INT ', $t, ' ', implode(' ', $u), ' created_at=', Schema::hasColumn($t, 'created_at') ? 1 : 0, ' started_at=', Schema::hasColumn($t, 'started_at') ? 1 : 0, "\n";
    }
}
foreach (Schema::getTables() as $t) foreach (Schema::getColumns($t['name']) as $c) if (str_contains($c['type_name'], 'int') && preg_match('/_id$|_ids$/', $c['name'])) echo 'REF ', $t['name'], '.', $c['name'], "\n";
