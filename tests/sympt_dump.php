<?php
// Sortie JSON du module symptômes sur le fixture : php tests/sympt_dump.php <intime 0|1> [region] [sexe]
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Sheets\FixtureSheetsSource; use Pharmaco\Services\{MpoxDataset, SymptomAnalytics};
$ds = (new MpoxDataset())->load(new FixtureSheetsSource(__DIR__ . '/fixtures/mpox_synthetic.json'));
$f = array_filter(['region' => $argv[2] ?? '', 'sex' => $argv[3] ?? '']);
if ($f) { $ds = $ds->filter($f); }
echo json_encode((new SymptomAnalytics($ds, ($argv[1] ?? '0') === '1'))->build('eruption'), JSON_UNESCAPED_UNICODE);
