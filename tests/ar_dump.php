<?php
// Sortie JSON du taux d'attaque sur le fixture : php tests/ar_dump.php <basis> [region]
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Sheets\FixtureSheetsSource; use Pharmaco\Services\{MpoxDataset, AttackRateService};
$full = MpoxDataset::load(new FixtureSheetsSource(__DIR__ . '/fixtures/mpox_synthetic.json'));
$region = $argv[2] ?? ''; $ds = $region !== '' ? $full->filter(['region' => $region]) : $full;
echo json_encode((new AttackRateService($ds, $full))->compute($argv[1] ?? 'confirmed', $region ?: null), JSON_UNESCAPED_UNICODE);
