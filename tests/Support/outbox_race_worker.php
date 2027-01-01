<?php

/**
 * عاملُ إرسالٍ مستقلٌّ لاختبار السباق (OutwardRaceTest): عمليةٌ وحدَها واتصالٌ وحدَه، تنتظر لحظةً متّفقاً عليها ثم تُفرغ الصفَّ نفسَه،
 * وتطبع ما أرسلته. لا يخرج منها بريدٌ: ناقلُها في الذاكرة. الوسيط: <لحظةُ البدء>
 */
require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['mail.default' => 'array']);

$sent = [];
Illuminate\Support\Facades\Event::listen(Illuminate\Mail\Events\MessageSent::class, function ($e) use (&$sent): void { $sent[] = (string) $e->message->getTextBody(); });
Illuminate\Support\Facades\DB::select('select 1');
while (microtime(true) < (float) $argv[1]) usleep(200);
Illuminate\Support\Facades\Artisan::call('hub:outbox', ['--limit' => 200]);
echo json_encode($sent);
