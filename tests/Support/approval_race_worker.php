<?php

/**
 * عاملٌ مستقلٌّ لاختبار سباق الاعتماد (ApprovalRaceTest): عمليةٌ وحدَها واتصالٌ وحدَه، تنتظر لحظةً متّفقاً عليها
 * ثم تحسم الطلباتِ نفسَها، أو تقدّم على السجل نفسِه. الوسائط: <لحظةُ البدء> <معرّفُ المستخدم> <decide|submit> <approve|reject> <المعرّفات> [الخطوةُ المعروضة]
 */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[, $at, $uid, $do, $what, $ids] = $argv;
$user = App\Models\User::findOrFail($uid);
Illuminate\Support\Facades\Auth::login($user);
Illuminate\Support\Facades\DB::select('select 1');

$out = ['decided' => 0, 'did' => 0, 'refused' => 0, 'submitted' => 0, 'steps' => 0];
foreach (explode(',', $ids) as $i => $id) {
    while (microtime(true) < (float) $at + $i * 0.25) usleep(200);
    if ($do === 'submit') {
        App\Support\Platform\ApprovalService::submit(hub_mod('tasks'), 'tasks', 'e', App\Models\Task::findOrFail($id),
            Illuminate\Http\Request::create('/', 'POST', ['title' => 'طلبُ ' . getmypid()]), ['title']);
        $out['submitted']++;
        continue;
    }
    $r = App\Support\Platform\ApprovalService::decide($id, $what, $user, isset($argv[6]) ? ['seen_step' => $argv[6]] : []);
    $out[$r->decided() ? 'decided' : ($r->status < 400 ? 'steps' : 'refused')]++;
    $out['did'] += (int) $r->did;
}
echo json_encode($out);
