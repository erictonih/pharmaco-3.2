<?php /** @var array $fc */ /** @var array $P */
if (!$fc['ok']): foreach ($fc['warnings'] as $w): ?><p class="ml-warn"><?= h($w) ?></p><?php endforeach; return; endif;
$B = $fc['models'][$fc['best']]; $G = $fc['growth']; $q = http_build_query($P['qs'] + ['section' => 'forecast']); ?>
<div class="grid g4" style="margin-bottom:12px">
  <div class="dv-card ml-k1"><div class="muted">Cas prévus (<?= $P['hz'] ?> sem.)</div><div class="ml-kpi"><?= fr($fc['sum_next']) ?></div><div class="muted"><?= h($B['label']) ?></div></div>
  <div class="dv-card ml-k2"><div class="muted">Tendance</div><div class="ml-kpi" style="font-size:1.2rem"><?= $G['trend'] === 'hausse' ? '<span class="ml-up">Hausse</span>' : ($G['trend'] === 'baisse' ? '<span class="ml-down">Baisse</span>' : 'Stable') ?></div><div class="muted"><?= ($G['pct'] >= 0 ? '+' : '') . fr($G['pct'], 1) ?> %/sem. [<?= fr($G['lo'], 1) ?> ; <?= fr($G['hi'], 1) ?>]</div></div>
  <div class="dv-card ml-k3"><div class="muted"><?= $G['half'] !== null ? 'Division par 2' : 'Doublement' ?></div><div class="ml-kpi"><?= $G['double'] !== null ? fr($G['double'], 1) . ' sem.' : ($G['half'] !== null ? fr($G['half'], 1) . ' sem.' : '—') ?></div></div>
  <div class="dv-card ml-k4"><div class="muted">Erreur backtest (MAE)</div><div class="ml-kpi"><?= fr($B['mae'], 1) ?> <span style="font-size:.9rem">cas/sem.</span></div></div>
</div>
<?php foreach ($fc['warnings'] as $w): ?><p class="ml-warn">⚠ <?= h($w) ?></p><?php endforeach; ?>
<div class="dv-card"><div class="dv-card-header">Cas observés et prévus (IC 80 % / 95 %) <span class="ml-type">Courbe + bandes</span></div><div class="chart-box tall"><canvas id="cFc"></canvas></div></div>
<div class="grid g2" style="margin-top:12px;align-items:start">
  <div class="dv-card" style="padding:12px"><table class="ml-tbl"><thead><tr><th>Semaine</th><th>Prévu</th><th>IC 80 %</th><th>IC 95 %</th></tr></thead><tbody>
    <?php foreach ($fc['forecast'] as $r): ?><tr><td><?= h($r['week']) ?></td><td><b><?= fr($r['point'], 1) ?></b></td><td><?= fr($r['lo80'], 0) ?> – <?= fr($r['hi80'], 0) ?></td><td><?= fr($r['lo95'], 0) ?> – <?= fr($r['hi95'], 0) ?></td></tr><?php endforeach; ?></tbody></table>
    <p style="margin:8px 0 0"><a class="dv-btn dv-btn-outline" href="/ml/export?<?= h($q) ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
  <div class="dv-card" style="padding:12px"><table class="ml-tbl"><thead><tr><th>Modèle</th><th>MAE</th><th>RMSE</th><th>sMAPE</th></tr></thead><tbody>
    <?php foreach ($fc['models'] as $k => $m): ?><tr class="<?= $k === $fc['best'] ? 'ml-best' : '' ?>"><td><?= h($m['label']) ?><?= $k === $fc['best'] ? ' ✓' : '' ?></td><td><?= fr($m['mae'], 1) ?></td><td><?= fr($m['rmse'], 1) ?></td><td><?= fr($m['smape'], 0) ?> %</td></tr><?php endforeach; ?></tbody></table></div>
</div>
