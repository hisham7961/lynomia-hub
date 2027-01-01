<?php

/** عاملٌ مستقلٌّ لـLegalOfficerRaceTest: النموذجُ مزيَّفٌ ولا يخرج طلبٌ إلى أحد. يطبع متى سُئل النموذجُ ومتى أجاب */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['mail.default' => 'array']);
Illuminate\Support\Carbon::setTestNow($argv[2]);
Carbon\CarbonImmutable::setTestNow($argv[2]);
$asked = [];
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(function ($r) use (&$asked) {
    $from = microtime(true);
    usleep(1500000);
    $asked[] = [$from, microtime(true), (string) $r->body()];

    return Illuminate\Support\Facades\Http::response(Tests\Feature\AskHub\LiteLlmFixtures::answer((string) json_encode(['act' => 'draft', 'text' => 'ينقص الملفَّ بنودٌ تُستكمل [#3].', 'followup' => null], JSON_UNESCAPED_UNICODE), Tests\Feature\AskHub\LiteLlmFixtures::usage()), 200);
});
Illuminate\Support\Facades\DB::select('select 1');
while (microtime(true) < (float) $argv[1]) usleep(200);
$did = App\Support\Ai\Workforce\Runner::tick(20);
echo json_encode(['worked' => $did['worked'], 'asked' => $asked], JSON_UNESCAPED_UNICODE);
