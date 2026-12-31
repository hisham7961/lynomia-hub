<?php

/**
 * عاملٌ مستقلٌّ لاختبار `TwoAtOnceAnswerOneQuestionTest`: عمليةٌ وحدَها واتصالٌ وحدَه، تنتظر لحظةً متّفقاً عليها ثم تجيب عن
 * سؤالٍ أو تشغّل القواعد.
 *
 * الوسائط: <لحظةُ البدء> <الشركة> <yes|no|match> [<السؤال> <القفل> <الحساب>]
 */

use App\Models\Fabric\FabricEntityLink;
use App\Models\User;
use App\Support\Fabric\Identity\Decision;
use App\Support\Fabric\Identity\DecisionRefused;
use App\Support\Fabric\Identity\Matcher;
use App\Support\Fabric\Identity\Things;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[, $at, $company, $what] = $argv;
[$question, $lock, $by] = array_slice($argv, 4) + [null, null, null];
$link = $question === null ? null : FabricEntityLink::query()->where('company_id', $company)->findOrFail((int) $question);
$who = $by === null ? null : User::query()->findOrFail($by);

// بين ما تقرؤه القواعدُ وما تكتبه مهلةٌ: من لا ينتظر دورَه يقرأ فيها ما لم يُكتب بعد
if ($what === 'match') DB::listen(static function ($query): void {
    if (str_contains($query->sql, 'fabric_entity_links') && in_array('rejected', $query->bindings, true)) usleep(400_000);
});

while (microtime(true) < (float) $at) usleep(200);
try {
    if ($what === 'match') {
        $done = $app->make(Matcher::class)->propose($company, 'product');
        echo json_encode(['came' => 'matched', 'linked' => $done->linked, 'asked' => $done->asked]);
        exit;
    }
    $decision = new Decision($who, 'عند السباق', (int) $lock);
    $what === 'yes' ? $app->make(Things::class)->link($link, $decision) : $app->make(Things::class)->reject($link, $decision);
    echo json_encode(['came' => $what]);
} catch (DecisionRefused $no) {
    echo json_encode(['came' => $no->why]);
}
