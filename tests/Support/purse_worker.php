<?php

/**
 * عاملٌ مستقلٌّ (TwentyRunsOneCapTest): جولةٌ واحدةٌ في عمليةٍ واتصالٍ وحدَها، تحجز على سقف مكتبها ومحفظتها ثم تلتزم بما أُنفق.
 * الوسائط: <لحظةُ البدء> <المكتب> <المهمّة> <الجولة>
 */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Support\Ai\Governance\AiBudgets;

[, $at, $office, $order, $run] = $argv;
while (microtime(true) < (float) $at) usleep(100);
$r = AiBudgets::reserve(['office_id' => $office, 'order_id' => $order, 'purses' => [AiBudgets::purse($run, 'run', 'سقف الجولة', 1_000, 0)]], 100);
if ($r['ok']) AiBudgets::commit($r['holds'], 100, 10);
echo json_encode(['won' => $r['ok'], 'again' => isset($r['retry_at'])]);
