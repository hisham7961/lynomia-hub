<?php
// php pagesweep.php <repo> <sqlite> [api]: يفتح كل صفحة GET بحساب المالك ويطبع ما أجاب 500
[$_, $root, $db] = $argv; chdir($root);
foreach (['APP_ENV' => 'local', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $db, 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'APP_DEBUG' => 'false'] as $k => $v) { putenv("$k=$v"); $_ENV[$k] = $v; $_SERVER[$k] = $v; }
require 'vendor/autoload.php'; $app = require 'bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\{Auth, DB, Route, Schema};
$owner = App\Models\User::whereHas('role', fn ($q) => isset($argv[3]) ? $q->where('name', $argv[3]) : $q->where('is_owner', true))->orderBy('created_at')->first() ?? exit("لا حساب بهذا الدور\n");
$ids = [];
foreach (hub_modules() as $m => $d) if (Schema::hasTable($d['table'])) $ids[$m] = DB::table($d['table'])->when(Schema::hasColumn($d['table'], 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))->orderBy('id')->value('id');
$urls = [];
foreach (Route::getRoutes() as $r) {
    if (! in_array('GET', $r->methods(), true)) continue;
    $uri = $r->uri(); if (str_starts_with($uri, 'api/') || str_contains($uri, '_') && str_starts_with($uri, '_')) continue;
    if (preg_match('/logout|backup.*download/', $uri)) continue;
    if (! str_contains($uri, '{')) { $urls[] = '/' . ltrim($uri, '/'); continue; }
    if (str_contains($uri, '{module}')) {
        foreach ($ids as $m => $id) {
            $u = str_replace('{module}', $m, $uri);
            if (preg_match('/\{(id|record|recordId|row)\??\}/', $u)) { if (! $id) continue; $u = preg_replace('/\{(id|record|recordId|row)\??\}/', $id, $u); }
            $u = preg_replace('#/\{[^}]+\?\}#', '', $u);
            if (! str_contains($u, '{')) $urls[] = '/' . $u;
        }
        continue;
    }
    // m/xxx/{id} أو مسارات بمعرّف واحد: يُجرَّب بمعرّف من الوحدة التي يسمّيها اسم المسار
    $first = explode('.', (string) $r->getName())[0];
    $map = ['fin' => 'fin', 'quotes' => 'quotes', 'projects' => 'projects', 'users' => 'users', 'clients' => 'clients', 'companies' => 'companies', 'contracts' => 'contracts', 'decisions' => 'decisions', 'hr' => 'hr', 'tasks' => 'tasks', 'assets' => 'assets', 'payroll' => 'payroll', 'kpis' => 'kpis'];
    if (isset($map[$first]) && ! empty($ids[$map[$first]])) { $u = preg_replace('/\{[^}]+\}/', $ids[$map[$first]], $uri, 1); $u = preg_replace('#/\{[^}]+\?\}#', '', $u); if (! str_contains($u, '{')) $urls[] = '/' . $u; }
}
$urls = array_values(array_unique($urls)); $bad = 0; $by = [];
foreach ($urls as $u) {
    $app->forgetScopedInstances(); Auth::guard('web')->setUser($owner); $app['cache']->store()->getStore()->flush();
    $req = Illuminate\Http\Request::create($u, 'GET', [], [], [], ['HTTP_HOST' => '127.0.0.1', 'HTTP_USER_AGENT' => 'sweep']);
    ob_start();
    try { $res = $kernel->handle($req); $s = $res->getStatusCode(); $e = $res->exception ?? null; if ($res instanceof Symfony\Component\HttpFoundation\StreamedResponse && $s === 200) { try { $res->sendContent(); } catch (Throwable $x) { $s = 599; $e = $x; } } } catch (Throwable $x) { $s = 598; $e = $x; }
    ob_end_clean();
    $by[$s] = ($by[$s] ?? 0) + 1;
    if ($s >= 500) { $bad++; while ($e && $e->getPrevious() && ! $e instanceof PDOException) $e = $e->getPrevious(); echo $s, ' ', $u, ' | ', $e ? mb_substr(preg_replace('/\s+/', ' ', $e->getMessage()), 0, 170) : '—', "\n"; }
}
echo 'الصفحات: ', count($urls), ' ', json_encode($by), "\n";
