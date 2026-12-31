<?php

/**
 * عاملٌ مستقلٌّ لسباق الدفتر (AiLedgerRaceTest): عمليةٌ وحدَها واتصالٌ وحدَه.
 * في كلِّ دورة: كلُّ العمّال يحجزون على ميزانيّةٍ واحدة في اللحظة نفسِها، ثم يقيّدون كلفةَ نداءٍ واحدٍ في اللحظة نفسِها.
 * الوسائط: <لحظةُ البدء> <الدورات>
 */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AiUsageEvent;
use App\Support\Ai\Governance\AiBudgets;
use App\Support\Ai\Governance\AiGovernance;

[, $at, $rounds] = $argv;
$until = function (float $t) { while (microtime(true) < $t) usleep(100); };

$out = ['reserved' => 0, 'billed' => 0];
for ($i = 0; $i < (int) $rounds; $i++) {
    $e = AiUsageEvent::query()->where('correlation', "race-{$i}")->orderBy('id')->firstOrFail();
    $until((float) $at + $i * 0.4);
    $out['reserved'] += (int) AiBudgets::reserve(['purpose' => "race-{$i}"], 400)['ok'];
    $until((float) $at + $i * 0.4 + 0.2);
    $out['billed'] += (int) AiGovernance::billed($e, 250, 30);
}
echo json_encode($out);
