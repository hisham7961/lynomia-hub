<?php

/**
 * عاملٌ مستقلٌّ لاختبار السباق الحقيقيّ (RaceTest): عمليةٌ وحدَها واتصالٌ وحدَه، تنتظر لحظةً متّفقاً عليها
 * ثم ترفع التنبيهَ وتفتح المعالجةَ نفسيهما. الوسائط: <لحظةُ البدء> <معرّفُ المستخدم> <الدورات> <بادئةُ المفتاح>
 */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[, $at, $uid, $rounds, $tag] = $argv;
$user = App\Models\User::findOrFail($uid);
Illuminate\Support\Facades\Auth::login($user);
Illuminate\Support\Facades\DB::select('select 1');

$out = ['raised' => 0, 'created' => 0];
for ($i = 0; $i < (int) $rounds; $i++) {
    while (microtime(true) < (float) $at + $i * 0.12) usleep(200);
    $a = App\Support\Ops\AlertEngine::raise("{$tag}:{$i}", ['title' => 'سباق', 'recipients' => [$uid]]);
    $r = App\Support\Ops\Remediation::open(['kind' => 'sales', 'module' => null, 'record' => null,
        'key' => "{$tag}:{$i}", 'title' => 'سباق', 'body' => 'سباق']);
    $out['raised'] += (int) ($a['outcome'] === 'raised');
    $out['created'] += (int) $r['created'];
}
echo json_encode($out);
