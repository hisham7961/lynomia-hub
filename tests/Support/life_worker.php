<?php

/** عاملٌ مستقلٌّ (BudgetLifeRaceTest): يُنهي أو يجيب أو يُفوتر النداءاتِ نفسَها مع غيره. الوسائط: <لحظةُ البدء> <العمل> <المعرّفات> */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AiUsageEvent;
use App\Support\Ai\Governance\{AiGovernance, AiLedger};

[, $at, $do, $ids] = $argv;
$all = AiUsageEvent::query()->whereIn('id', explode(',', $ids))->orderBy('id')->get();
$holds = $all->mapWithKeys(fn ($e) => [$e->id => array_map(fn ($h) => array_diff_key($h, ['kept' => 1]), AiLedger::holdsOf($e))]);
while (microtime(true) < (float) $at) usleep(100);
$n = 0;
if ($do === 'cap') {
    // سقفٌ يوضع على المهمّة والنداءاتُ تُسوّى، ثم يُعطَّل ويعود
    $b = App\Models\AiBudget::create(['key' => 'race-' . getmypid(), 'label' => 'x', 'scope_type' => 'order', 'scope_id' => $all[0]->order_id, 'period' => 'total', 'limit_micro' => 9_000_000, 'enforce' => true, 'enabled' => true]);
    for ($k = 0; $k < 6; $k++) { usleep(15_000); $b->update(['enabled' => ! $b->enabled]); $n++; }
    $all = [];
}
foreach ($all as $i => $e) {
    if ($do === 'expire') { if ($i % 5 === 0) $n += AiLedger::expireStale(10); usleep(3000); }
    elseif ($do === 'answer') { AiGovernance::settleOk($e, $holds[$e->id], [], [], 5); $n++; }
    else for ($k = 0; $k < 4; $k++) { $n += (int) AiGovernance::billed($e, 777, 9); usleep(1500); }
}
echo $n;
