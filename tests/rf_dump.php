<?php
// php tests/rf_dump.php <issue> <synth:graine:n> [trees] [bootstrap 0|1] [mtry] -> JSON avec débogage
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Services\ForestService;
$GLOBALS['argv_rf'] = $argv; $argv2 = $argv; $argv = [$argv2[0], $argv2[1], $argv2[2]];
ob_start(); include __DIR__ . '/clf_rows.php'; ob_end_clean();     // fournit $rows et $symptoms
$t = microtime(true);
$r = ForestService::run($rows, $symptoms, $argv2[1], ['trees' => (int) ($argv2[3] ?? 100), 'bootstrap' => ($argv2[4] ?? '1') === '1', 'mtry' => (int) ($argv2[5] ?? 0) ?: null, 'debug' => true, 'min_events' => 10, 'depth' => (int) ($argv2[6] ?? 6), 'leaf' => (int) ($argv2[7] ?? 5)]);
$r['sec'] = microtime(true) - $t; echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
