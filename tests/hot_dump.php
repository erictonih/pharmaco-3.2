<?php
// php tests/hot_dump.php [trim] -> JSON des districts en hausse sur le fixture
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Sheets\FixtureSheetsSource; use Pharmaco\Services\{MpoxDataset, HotspotService};
$ds = MpoxDataset::load(new FixtureSheetsSource(__DIR__ . '/fixtures/mpox_synthetic.json'));
$out = HotspotService::run($ds->cases, (int) ($argv[1] ?? 1));
$out['cases'] = array_map(fn($c) => ['d' => $c['district'], 'w' => $c['week']], $ds->cases);
echo json_encode($out, JSON_UNESCAPED_UNICODE);
