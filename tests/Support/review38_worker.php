<?php
// يرسل طلباتٍ حقيقيّةً في مواعيدَ متّفقٍ عليها: [بداية، ملفّ JSON بالطلبات]
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
Illuminate\Support\Facades\DB::select('select 1');
$out = [];
foreach (json_decode((string) file_get_contents($argv[2]), true) as $n => [$uri, $bearer, $body]) {
    $at = (float) $argv[1] + $n * 0.12 + ($argv[3] ?? 0) * ($n % 10) * 0.0006;   // الثاني يتأخّر قليلاً متدرّجاً
    while (microtime(true) < $at) usleep(50);
    $app['auth']->forgetGuards();
    if ($uri === '@suspend') {
        $app->instance('request', Illuminate\Http\Request::create('/'));
        try {
            Illuminate\Support\Facades\DB::transaction(fn () => App\Models\User::find($bearer)->update(['status' => 'موقوف']));
            $out[] = [200, ''];
        } catch (Throwable $e) {
            $out[] = [500, mb_substr($e->getMessage(), 0, 330)];
        }
        continue;
    }
    $r = Illuminate\Http\Request::create($uri, 'POST', [], [], [], ['REMOTE_ADDR' => '10.9.' . intdiv($n, 200) . '.' . ($n % 200 + 1),
        'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'] + ($bearer ? ['HTTP_AUTHORIZATION' => 'Bearer ' . $bearer] : []), json_encode($body));
    $res = $kernel->handle($r);
    $out[] = [$res->getStatusCode(), $res->getStatusCode() >= 500 ? mb_substr(isset($res->exception) ? $res->exception->getMessage() : (string) $res->getContent(), 0, 330) : ""];
}
echo json_encode($out);
