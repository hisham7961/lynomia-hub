<?php

/** عاملٌ مستقلٌّ لـSecondLookRaceTest: الويبُ مزيَّفٌ والبريدُ في الذاكرة، ويطبع ما خرج منه */
require __DIR__ . '/../../../vendor/autoload.php';
$app = require __DIR__ . '/../../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['mail.default' => 'array']);
$out = [];
Illuminate\Support\Facades\Http::fake(function ($r) use (&$out) { usleep(3000); $out[] = 'h:' . $r->body(); return Illuminate\Support\Facades\Http::response(['ok' => 1], 200); });
Illuminate\Support\Facades\Event::listen(Illuminate\Mail\Events\MessageSent::class, function ($e) use (&$out): void { $out[] = 'm:' . $e->message->getTextBody(); });
Illuminate\Support\Facades\DB::select('select 1');
while (microtime(true) < (float) $argv[1]) usleep(200);
Illuminate\Support\Facades\Artisan::call('hub:outbox', ['--limit' => 200]);
echo json_encode($out);
