<?php

/** عاملٌ مستقلٌّ (AdoptTest): يضمّ نداءاتِ المهمّة إلى السقف نفسِه مع غيره. الوسائط: <لحظةُ البدء> <السقف> */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$b = App\Models\AiBudget::query()->findOrFail($argv[2]);
while (microtime(true) < (float) $argv[1]) usleep(50);
for ($i = 0; $i < 5; $i++) App\Support\Ai\Governance\AiBudgets::adopt($b);
