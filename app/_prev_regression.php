<?php use Pharmaco\Services\StatsService; /** @var array $trend */ /** @var array $delay */ /** @var array $P */
$q = http_build_query($P['qs'] + ['section' => 'regression']);
if (!$trend['ok']): ?><p class="ml-warn"><?= h($trend['warnings'][0] ?? '') ?></p>
<?php else: $TF = $trend['fit']; $c1 = $TF['coef'][1]; ?>
<div class="grid g4" style="margin-bottom:12px">
  <div class="dv-card ml-k1"><div class="muted">Pente (cas/sem. par sem.)</div><div class="ml-kpi"><?= ($c1['beta'] >= 0 ? '+' : '') . fr($c1['beta'], 2) ?></div><div class="muted">[<?= fr($c1['lo'], 2) ?> ; <?= fr($c1['hi'], 2) ?>] · p <?= StatsService::fmtP($c1['p']) ?></div></div>
  <div class="dv-card ml-k2"><div class="muted">R² / ajusté</div><div class="ml-kpi"><?= fr($TF['r2'], 2) ?> <span style="font-size:.9rem">/ <?= fr($TF['r2_adj'], 2) ?></span></div></div>
  <div class="dv-card ml-k3"><div class="muted">RMSE</div><div class="ml-kpi"><?= fr($TF['rmse'], 1) ?> <span style="font-size:.9rem">cas</span></div><div class="muted"><?= $trend['n'] ?> sem. · F p <?= StatsService::fmtP($TF['F_p']) ?></div></div>
  <div class="dv-card ml-k4"><div class="muted">Durbin-Watson</div><div class="ml-kpi"><?= $TF['dw'] !== null ? fr($TF['dw'], 2) : '—' ?></div></div>
</div>
<?php if ($TF['dw'] !== null && ($TF['dw'] < 1.2 || $TF['dw'] > 2.8)): ?><p class="ml-warn">⚠ Résidus autocorrélés (Durbin-Watson <?= fr($TF['dw'], 2) ?>) : p et IC trop optimistes.</p><?php endif; ?>
<div class="dv-card"><div class="dv-card-header">Tendance linéaire des cas par semaine <span class="ml-type">Nuage de points + droite + bandes</span></div><div class="chart-box tall"><canvas id="cReg"></canvas></div></div>
<div class="grid g2" style="margin-top:12px;align-items:start">
  <div class="dv-card"><div class="dv-card-header">Résidus vs ajustés <span class="ml-type">Nuage de points</span></div><div class="chart-box"><canvas id="cRegRes"></canvas></div></div>
  <div class="dv-card"><div class="dv-card-header">Résidus <span class="ml-type">Q-Q plot</span></div><div class="chart-box"><canvas id="cRegQQ"></canvas></div></div>
</div>
<?php endif; ?>
<div class="dv-card" style="padding:12px;margin-top:12px"><div class="dv-card-header">Délai début des signes → notification <?= $P['dlog'] ? '(ln(1 + jours))' : '(jours)' ?></div>
<?php if (!$delay['ok']): foreach ($delay['warnings'] as $w): ?><p class="ml-warn" style="margin:0"><?= h($w) ?></p><?php endforeach; else: $DF = $delay['fit']; ?>
  <p style="margin:0 0 8px"><b><?= fr($DF['n']) ?></b> dossiers · R² <b><?= fr($DF['r2'], 3) ?></b> (ajusté <?= fr($DF['r2_adj'], 3) ?>) · F p <?= StatsService::fmtP($DF['F_p']) ?> · RMSE <?= fr($DF['rmse'], 2) ?> · DW <?= fr($DF['dw'], 2) ?></p>
  <?php foreach ($delay['warnings'] as $w): ?><p class="ml-warn">⚠ <?= h($w) ?></p><?php endforeach; ?>
  <div class="grid g2" style="align-items:start"><div style="overflow:auto"><table class="ml-tbl"><thead><tr><th>Variable</th><th>Coef.</th><th>IC95 %</th><th>p</th><th>VIF</th></tr></thead><tbody>
    <?php foreach ($DF['coef'] as $i => $c): ?><tr><td><?= h($c['name']) ?></td><td><b><?= fr($c['beta'], 3) ?></b></td><td><?= fr($c['lo'], 2) ?> ; <?= fr($c['hi'], 2) ?></td><td><?= StatsService::fmtP($c['p']) ?></td><td><?= $i > 0 && isset($DF['vif'][$i - 1]) && $DF['vif'][$i - 1] !== null ? fr($DF['vif'][$i - 1], 2) : '—' ?></td></tr><?php endforeach; ?></tbody></table>
    <p style="margin:8px 0 0"><a class="dv-btn dv-btn-outline" href="/ml/export?<?= h($q) ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
    <div><div class="dv-card-header" style="margin-top:0">Coefficients <span class="ml-type">Diagramme en forêt</span></div><div id="mlCoefD"></div></div></div>
  <div class="grid g3" style="margin-top:12px;align-items:start">
    <div><div class="dv-card-header">Observé vs prédit <span class="ml-type">Nuage de points</span></div><div class="chart-box"><canvas id="cDlObs"></canvas></div></div>
    <div><div class="dv-card-header">Résidus vs ajustés <span class="ml-type">Nuage de points</span></div><div class="chart-box"><canvas id="cDlRes"></canvas></div></div>
    <div><div class="dv-card-header">Résidus <span class="ml-type">Q-Q plot</span></div><div class="chart-box"><canvas id="cDlQQ"></canvas></div></div></div>
<?php endif; ?></div>
