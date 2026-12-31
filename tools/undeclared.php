<?php
// أعمدةُ كلِّ وحدةٍ التي لا يعلنها سجلُّها: ما قد يعود من الواجهة البرمجية خاماً
$repo = $argv[1];
require $repo . '/vendor/autoload.php';
$app = require $repo . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$std = ['id','created_at','updated_at','deleted_at','created_by','updated_by','version','archived','search_vec','meta'];
$all = [];
foreach (config('hub.modules') as $k => $d) {
    $t = $d['table'] ?? null;
    if (!$t || !Illuminate\Support\Facades\Schema::hasTable($t)) continue;
    $class = '\\App\\Models\\' . $d['model'];
    $m = new $class;
    $cols = array_diff(Illuminate\Support\Facades\Schema::getColumnListing($t), $std, array_column($d['fields'], 'col'), $m->getHidden());
    if ($cols) echo $k, (empty($d['api']) && array_key_exists('api', $d) ? ' (no api)' : ''), ': ', implode(', ', $cols), PHP_EOL;
}
