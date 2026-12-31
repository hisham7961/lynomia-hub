<?php
// php rawrefs.php <repo> [من-ترتيب] : كلُّ جدولٍ خامٍ في النسخة، وأعمدتُه التي تشير إلى غيره، وأعمدةُ الحال
chdir($argv[1]); require 'vendor/autoload.php';
$app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\Schema;
$raw = (new ReflectionClass(App\Console\Commands\HubBackup::class))->getConstant('RAW_TABLES');
foreach ($raw as $i => $t) {
    if (! Schema::hasTable($t)) { echo "$i $t: missing\n"; continue; }
    $c = array_column(Schema::getColumns($t), 'name');
    $refs = array_filter($c, fn ($x) => preg_match('/_id$/', $x) && ! in_array($x, ['company_id', 'user_id', 'client_id']));
    $state = array_intersect($c, ['state', 'status', 'version', 'number', 'round', 'position', 'deleted_at']);
    echo "$i $t: ", implode(',', $refs), ' | ', implode(',', $state), "\n";
}
