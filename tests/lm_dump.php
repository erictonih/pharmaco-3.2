<?php
// stdin JSON {"X":[[..]],"y":[..],"mode":"ols|math|trend", ...} -> JSON
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Services\{LinearModelService as L, MathStats as M};
$in = json_decode((string) stream_get_contents(STDIN), true);
if ($in['mode'] === 'math') {
    echo json_encode(['lg' => array_map([M::class, 'lgamma'], $in['lg']), 'ib' => array_map(fn($t) => M::incbeta(...$t), $in['ib']), 'tp' => array_map(fn($t) => M::tTwoSided(...$t), $in['tp']),
        'tq' => array_map(fn($t) => M::tQuantile(...$t), $in['tq']), 'fs' => array_map(fn($t) => M::fSurvival(...$t), $in['fs']), 'nq' => array_map([M::class, 'normQuantile'], $in['nq'])]); exit;
}
if ($in['mode'] === 'trend') { $r = L::trend($in['labels'], $in['y'], $in['n'], $in['h']); unset($r['fit']['V'], $r['fit']['qq'], $r['fit']['stud']); echo json_encode($r); exit; }
$names = array_map(fn($j) => 'x' . $j, array_keys($in['X'][0] ?? []));
echo json_encode(L::ols($in['X'], $in['y'], $names), JSON_PARTIAL_OUTPUT_ON_ERROR);
