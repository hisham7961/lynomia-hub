<?php
$root = $argv[1]; require $root . '/vendor/autoload.php';
$app = require $root . '/bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$raw = (new ReflectionClass(App\Console\Commands\HubBackup::class))->getConstant('RAW_TABLES');
foreach ($raw as $t) { if (! Schema::hasTable($t)) continue;
  $c = array_filter(Schema::getColumnListing($t), fn ($x) => preg_match('/revok|consum|used|block|disab|ended|closed|expire|cancel|active|enabled|status|state|superseded|rotated/i', $x));
  if ($c) echo str_pad($t, 28), implode(', ', $c), "\n"; }
