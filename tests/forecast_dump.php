<?php
// php tests/forecast_dump.php <horizon> <trim>  (série JSON sur stdin : {"2025-W01": 3, ...}) -> sortie JSON
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Services\ForecastService as F;
$w = json_decode((string) stream_get_contents(STDIN), true);
$r = F::run($w, (int) ($argv[1] ?? 4), (int) ($argv[2] ?? 1));
if ($r['ok']) {
    $y = $r['observed'];
    $r['dbg'] = ['ses' => F::ses($y), 'holt' => F::holt($y), 'pois' => F::poissonTrend($y)];
}
echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
