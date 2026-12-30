<?php

/**
 * عاملٌ مستقلٌّ لاختبار `TwoAtOnceTakeTheSameInOnceTest`: عمليةٌ وحدَها واتصالٌ وحدَه، تنتظر لحظةً متّفقاً عليها ثم تُدخل
 * مئةً وعشرين طلباً صفحاتٍ من عشرين.
 *
 * الوسائط: <لحظةُ البدء> <المصدر> <كيف جاءت> <حالةُ الطلب> <لحظةُ المصدر> <up|down> <plain|late>
 * و`late`: معاملةٌ أكبرُ قرأت قبل أن تُدخل، ودخل غيرُها بين قراءتها وإدخالها.
 */

use App\Models\Connect\ConnectSource;
use App\Support\Fabric\Contracts\Row;
use App\Support\Fabric\Contracts\SourceScope;
use App\Support\Fabric\Contracts\TakesFactsIn;
use App\Support\Fabric\Contracts\Taking;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../../vendor/autoload.php';
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

[, $at, $source, $mode, $state, $seen, $way, $how] = $argv;
$scope = SourceScope::of(ConnectSource::query()->findOrFail($source));
$rows = array_map(static fn (int $nth): Row => new Row((string) $nth, CarbonImmutable::parse($seen), ['placed_at' => '2026-03-02T09:00:00Z', 'state' => $state, 'currency' => 'KWD', 'total' => '12.5'],
    ['order_lines' => [['key' => 'a', 'sku' => 'ABC', 'quantity' => 1]]]), range(1, 120));

$work = static function () use ($scope, $rows, $mode, $way): array {
    $taken = ['fresh' => 0, 'changed' => 0, 'same' => 0, 'older' => 0, 'refused' => 0];
    foreach (array_chunk($way === 'up' ? $rows : array_reverse($rows), 20) as $page) {
        $one = app(TakesFactsIn::class)->take($scope, 'orders', $page, new Taking($mode, 'invented', 1));
        foreach (['fresh', 'changed', 'same', 'older'] as $what) $taken[$what] += $one->{$what};
        $taken['refused'] += count($one->refused);
    }

    return $taken;
};

$tries = 0;
while (microtime(true) < (float) $at) usleep(200);
$taken = $how === 'plain' ? $work() : DB::transaction(static function () use ($work, &$tries): array {
    // قراءةٌ عاديةٌ تثبّت ما تراه المعاملة
    DB::table('connect_sources')->count();
    if (++$tries === 1) usleep(2_500_000);

    return $work();
}, 3);
echo json_encode($taken + ['tries' => $tries]);
