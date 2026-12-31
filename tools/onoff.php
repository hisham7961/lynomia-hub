<?php
// php onoff.php <repo> : أعمدةُ التشغيل والإيقاف في كلِّ جدولٍ تستعيده النسخة
chdir($argv[1]); require 'vendor/autoload.php';
$app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Schema;
$raw = (new ReflectionClass(App\Console\Commands\HubBackup::class))->getConstant('RAW_TABLES');
$mods = []; foreach (hub_modules() as $k => $d) $mods[$d['table']] = $k;
foreach ([...$raw, ...array_keys($mods)] as $t) {
    if (! Schema::hasTable($t)) continue;
    $c = array_column(Schema::getColumns($t), 'name');
    $on = array_filter($c, fn ($x) => preg_match('/^(active|enabled|is_active|is_enabled|on|state|status|paused|revoked|disabled|frozen|stopped)|_enabled$|(revoked|disabled|paused|stopped|closed|lifted|blocked|suspended|retired|withdrawn|ended|cancelled)_(at|on)$/', $x));
    if ($on) echo isset($mods[$t]) ? 'M ' : 'R ', $t, ': ', implode(',', $on), "\n";
}
