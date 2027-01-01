<?php

/**
 * عاملٌ مستقلٌّ لاختبار `OneWriteRaceTest`: شخصٌ تحدّه شركاتُه يحفظ سجلّاً من كلِّ نموذجٍ مرقَّم في معاملة طلبه، مع غيره في
 * اللحظة نفسِها. الوسائط: <لحظةُ البدء> <معرّفُ المستخدم> <الدورات> <النماذجُ وحقولُها JSON>. ويطبع ما فشل.
 */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[, $at, $uid, $rounds, $models] = $argv;
Illuminate\Support\Facades\Auth::login(App\Models\User::findOrFail($uid));
$bad = [];
$i = 0;
for ($n = 0; $n < (int) $rounds; $n++) {
    foreach (json_decode($models, true) as $class => $with) {
        while (microtime(true) < (float) $at + $i * 0.08) usleep(200);
        $i++;
        try {
            App\Support\Access\CompanyAuthority::whole(function () use ($class, $with) {
                Illuminate\Support\Facades\DB::table('companies')->count();
                (new $class)->forceFill($with)->save();
            });
        } catch (Throwable $e) {
            $bad[] = $class . ': ' . mb_substr($e->getMessage(), 0, 200);
        }
    }
}
echo json_encode($bad, JSON_UNESCAPED_UNICODE);
