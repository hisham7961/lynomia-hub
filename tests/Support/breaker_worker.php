<?php

/**
 * عاملٌ مستقلٌّ لسباق القاطع (AiBreakerRaceTest): عمليةٌ وحدَها واتصالٌ وحدَه.
 * في كلِّ دورة: كلُّ العمّال يُبلغون إخفاقاً في اللحظة نفسِها، ثم يطلبون التجربةَ في اللحظة نفسِها.
 * الوسائط: <لحظةُ البدء> <الدورات> <أهو من يهيّئ ما بين الطورين؟>
 */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Ai\Gateway\AiBreaker;
use Illuminate\Support\Facades\DB;

[, $at, $rounds, $lead] = $argv;
AiBreaker::nextAt();
$until = function (float $t) { while (microtime(true) < $t) usleep(100); };

$out = ['opened' => 0, 'passed' => 0];
for ($i = 0; $i < (int) $rounds; $i++) {
    $t = (float) $at + $i * 0.6;
    $until($t);
    AiBreaker::heard(false);
    $until($t + 0.25);
    if ($lead) {
        $out['opened'] += DB::table('ai_breakers')->whereNotNull('opened_at')->count();
        DB::table('ai_breakers')->update(['opened_at' => now()->subSeconds(AiBreaker::COOLDOWN + 5)]);
    }
    $until($t + 0.35);
    $out['passed'] += (int) AiBreaker::enter()['pass'];
    $until($t + 0.5);
    if ($lead) DB::table('ai_breakers')->delete();
}
echo json_encode($out);
