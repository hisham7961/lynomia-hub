<?php

/** عاملُ `QuoteNumbersReviewTest`: <لحظةُ البدء> <المستخدم> <الدورات> <run|outer|empty>. يطبع ما فشل وأطولَ انتظار */
require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

[, $at, $uid, $rounds, $how] = $argv;
Illuminate\Support\Facades\Auth::login(App\Models\User::findOrFail($uid));
$co = App\Models\Company::firstOrFail()->id;
$bad = [];
$max = 0;
for ($n = 0; $n < (int) $rounds; $n++) {
    if ($how === 'empty') {
        while (microtime(true) < (float) $at + $n * 0.25 - 0.1) usleep(200);
        DB::table('quote_numbers')->delete();
        continue;
    }
    while (microtime(true) < (float) $at + $n * 0.25) usleep(200);
    $t = microtime(true);
    $make = fn () => App\Models\Quote::create(['company_id' => $co, 'title' => 'عرض', 'total' => 0]);
    try {
        // outer: معاملةٌ أوسعُ أقدم (نسخُ عرض)، run: طلبُ من تحدّه شركاتُه
        $how === 'outer' ? DB::transaction(function () use ($make) { DB::table('companies')->count(); $make(); }) : App\Support\Access\OneWrite::run($make);
    } catch (Throwable $e) {
        $bad[] = mb_substr($e->getMessage(), 0, 160);
    }
    $max = max($max, microtime(true) - $t);
}
echo json_encode(['bad' => $bad, 'max' => round($max, 2)], JSON_UNESCAPED_UNICODE);
