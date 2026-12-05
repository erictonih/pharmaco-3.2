<?php
// Sortie JSON des associations sur le fixture : php tests/stats_dump.php <issue> <ajustement> <famille> [region] [intime 0|1]
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Sheets\FixtureSheetsSource; use Pharmaco\Services\{MpoxDataset, SymptomAnalytics, AssociationService};
$ds = MpoxDataset::load(new FixtureSheetsSource(__DIR__ . '/fixtures/mpox_synthetic.json'));
if (($argv[4] ?? '') !== '') { $ds = $ds->filter(['region' => $argv[4]]); }
$svc = new SymptomAnalytics($ds, ($argv[5] ?? '0') === '1');
$r = AssociationService::compute($svc->statRows(), $svc->statSymptoms(), $argv[1], $argv[2], $argv[3]);
foreach ($r['rows'] as &$t) { unset($t['reading']); } 
echo json_encode($r, JSON_UNESCAPED_UNICODE);
