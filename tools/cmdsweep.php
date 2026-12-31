<?php
// php cmdsweep.php <repo> <sqlite>: يشغّل كل أمر مجدول على قاعدةٍ لم تُرحَّل ويطبع ما رمى
[$_, $root, $db] = $argv; chdir($root);
foreach (['APP_ENV' => 'local', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Artisan;
Illuminate\Support\Facades\Http::fake();
$cmds = [];
foreach ($app->make(Illuminate\Console\Scheduling\Schedule::class)->events() as $e) if (preg_match("/artisan'? (.+)$/", (string) $e->command, $m)) $cmds[] = trim(str_replace("'", '', $m[1]));
foreach (array_unique([...$cmds, 'hub:schema-check', 'hub:backup --keep=14']) as $c) {
    $t = microtime(true);
    try { $code = Artisan::call($c); $out = trim(Artisan::output()); } catch (Throwable $x) { $code = 'رمى'; $out = $x->getMessage(); }
    echo str_pad((string) $code, 4), ' ', round(microtime(true) - $t, 1), 'ث ', $c, ' | ', mb_substr(preg_replace('/\s+/', ' ', $out), $code === 0 ? -140 : 0, 260), "\n";
}
echo 'أخطاءٌ سُجّلت: ', Illuminate\Support\Facades\DB::table('error_events')->where('created_at', '>=', now()->subMinutes(30))->count(), "\n";
foreach (Illuminate\Support\Facades\DB::table('error_events')->where('created_at', '>=', now()->subMinutes(30))->orderBy('id')->limit(40)->get() as $e) echo '  - ', mb_substr(preg_replace('/\s+/', ' ', (string) $e->message), 0, 200), "\n";
