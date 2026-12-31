<?php
// php auditmods2.php <repo>: كل نداء hub_audit بوحدة حرفية خارج السجل وبمعرّف سجل
$root = $argv[1]; chdir($root); require 'vendor/autoload.php'; $app = require 'bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));
$out = [];
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') continue;
    $src = file_get_contents($f->getPathname());
    if (!str_contains($src, 'hub_audit(')) continue;
    $t = token_get_all($src); $n = count($t);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($t[$i]) || !in_array($t[$i][0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || ltrim($t[$i][1], '\\') !== 'hub_audit') continue;
        for ($p = $i - 1; $p > 0 && is_array($t[$p]) && $t[$p][0] === T_WHITESPACE; $p--);
        if (is_array($t[$p]) && $t[$p][0] === T_FUNCTION) continue;
        $j = $i + 1; while (!is_string($t[$j]) || $t[$j] !== '(') $j++;
        $d = 0; $args = ['']; 
        for (; $j < $n; $j++) { $x = is_array($t[$j]) ? $t[$j][1] : $t[$j];
            if (in_array($x, ['(', '[', '{'], true)) { $d++; if ($d === 1) continue; }
            if (in_array($x, [')', ']', '}'], true)) { $d--; if ($d === 0) break; }
            if ($d === 1 && $x === ',') { $args[] = ''; continue; }
            $args[count($args) - 1] .= preg_replace('/\s+/', ' ', $x); }
        $args = array_map('trim', $args);
        $out[] = [substr($f->getPathname(), strlen($root) + 1) . ':' . $t[$i][2], $args[0] ?? '', $args[1] ?? 'null', $args[2] ?? 'null', $args[3] ?? 'null'];
    }
}
foreach ($out as [$at, $act, $mod, $rec, $name]) {
    if ($rec === 'null') continue;
    $lit = preg_match("/^'([^']*)'$/", $mod, $m) ? $m[1] : null;
    if ($lit !== null && hub_mod($lit)) { if ($lit === 'users') echo "USERS $at | $act | $rec | $name\n"; continue; }
    echo ($lit !== null ? "OUT   " : "VAR   ") . "$at | $act | $mod | $rec | $name\n";
}
