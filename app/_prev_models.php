<?php use Pharmaco\Services\StatsService; /** @var array $clf */ /** @var array $rf */ /** @var array $P */
$pc = static fn(?float $v, int $d = 1): string => $v === null ? '—' : fr($v * 100, $d) . ' %';
$q = http_build_query($P['qs']);
foreach (array_merge($clf['warnings'], array_map(fn($w) => 'Forêt : ' . $w, $rf['warnings'])) as $w): ?><p class="ml-warn">⚠ <?= h($w) ?></p><?php endforeach; ?>
<?php if ($clf['ok']): $T = $clf['threshold']; ?>
<div class="grid g4" style="margin-bottom:12px">
  <div class="dv-card ml-k1"><div class="muted">AUC (validation croisée)</div><div class="ml-kpi"><?= fr($clf['auc'], 2) ?></div><div class="muted">[<?= fr($clf['auc_ci']['lo'], 2) ?> ; <?= fr($clf['auc_ci']['hi'], 2) ?>]</div></div>
  <div class="dv-card ml-k2"><div class="muted">AUC âge seul</div><div class="ml-kpi"><?= fr($clf['auc_age'], 2) ?></div></div>
  <div class="dv-card ml-k3"><div class="muted">Brier</div><div class="ml-kpi"><?= fr($clf['brier'], 3) ?></div><div class="muted">réf. <?= fr($clf['brier_ref'], 3) ?> · gain <?= $clf['brier_skill'] !== null ? fr($clf['brier_skill'] * 100, 1) . ' %' : '—' ?></div></div>
  <div class="dv-card ml-k4"><div class="muted">Dossiers / événements</div><div class="ml-kpi"><?= fr($clf['n']) ?> / <?= fr($clf['events']) ?></div><div class="muted"><?= h($clf['outcome_label']) ?> <?= $pc($clf['prevalence']) ?></div></div>
</div>
<div class="grid g2" style="align-items:start">
  <div class="dv-card"><div class="dv-card-header">Calibration logistique <span class="ml-type">Points reliés vs diagonale</span></div><div class="chart-box"><canvas id="cCal"></canvas></div></div>
  <div class="dv-card"><div class="dv-card-header">Importance (baisse d'AUC) <span class="ml-type">Barres horizontales</span></div><div class="chart-box tall"><canvas id="cImp"></canvas></div></div>
</div>
<p style="margin:12px 0 0">Seuil de Youden <b><?= $pc($T['t']) ?></b> : sensibilité <b><?= $pc($T['sens']) ?></b> · spécificité <b><?= $pc($T['spec']) ?></b> · VPP <b><?= $pc($T['ppv']) ?></b> · VPN <b><?= $pc($T['npv']) ?></b></p>
<div class="dv-card" style="padding:12px;margin-top:12px"><div class="dv-card-header">Odds ratios (régression logistique)</div><div style="overflow:auto"><table class="ml-tbl"><thead><tr><th>Variable</th><th>Fréquence</th><th>OR</th><th>IC95 %</th></tr></thead><tbody>
  <?php foreach ($clf['coef'] as $c): ?><tr><td><?= h($c['label']) ?></td><td><?= $pc($c['prev'], 0) ?></td><td><b><?= StatsService::fmtNum($c['or']) ?></b></td><td><?= StatsService::fmtNum($c['lo']) ?> – <?= StatsService::fmtNum($c['hi']) ?></td></tr><?php endforeach; ?></tbody></table></div>
  <p style="margin:8px 0 0"><a class="dv-btn dv-btn-outline" href="/ml/export?<?= h($q . '&section=model') ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
<?php if ($clf['useful']): ?><div class="dv-card ml-sc" style="padding:12px;margin-top:12px"><div class="dv-card-header">Scénario (exploratoire)</div><div id="mlScen" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:2px 16px"></div>
  <p style="margin:10px 0 0">Risque estimé : <b id="mlRisk" style="font-size:1.3rem">—</b> <span class="muted">(prévalence <?= $pc($clf['prevalence']) ?>)</span></p></div><?php endif; ?>
<?php endif; ?>
<?php if ($rf['ok']): ?>
<h4 style="margin:18px 0 8px">Forêt aléatoire · <?= $rf['params']['trees'] ?> arbres</h4>
<div class="dv-card" style="padding:12px;margin-bottom:12px"><table class="ml-tbl"><thead><tr><th>Modèle</th><th>Évaluation</th><th>AUC</th><th>IC95 %</th><th>Brier</th></tr></thead><tbody>
  <?php if ($clf['ok']): ?><tr><td>Régression logistique</td><td>validation croisée 5×3</td><td><b><?= fr($clf['auc'], 3) ?></b></td><td><?= fr($clf['auc_ci']['lo'], 2) ?> – <?= fr($clf['auc_ci']['hi'], 2) ?></td><td><?= fr($clf['brier'], 3) ?></td></tr>
  <tr><td>Âge seul</td><td>validation croisée 5×3</td><td><?= fr($clf['auc_age'], 3) ?></td><td>—</td><td>—</td></tr><?php endif; ?>
  <tr class="ml-best"><td>Forêt aléatoire</td><td>hors sac</td><td><b><?= fr($rf['auc'], 3) ?></b></td><td><?= fr($rf['auc_ci']['lo'], 2) ?> – <?= fr($rf['auc_ci']['hi'], 2) ?></td><td><?= fr($rf['brier'], 3) ?></td></tr>
  <tr><td>Prévalence seule</td><td>—</td><td>0,500</td><td>—</td><td><?= fr($rf['brier_ref'], 3) ?></td></tr></tbody></table>
  <p style="margin:8px 0 0"><a class="dv-btn dv-btn-outline" href="/ml/export?<?= h($q . '&section=forest') ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
<div class="grid g2" style="align-items:start">
  <div class="dv-card"><div class="dv-card-header">Courbes ROC <span class="ml-type">Courbes</span></div><div class="chart-box"><canvas id="cRoc"></canvas></div></div>
  <div class="dv-card"><div class="dv-card-header">Calibration de la forêt <span class="ml-type">Points reliés vs diagonale</span></div><div class="chart-box"><canvas id="cRfCal"></canvas></div></div>
  <div class="dv-card"><div class="dv-card-header">Importance des variables <span class="ml-type">Barres horizontales</span></div><div class="chart-box tall"><canvas id="cRfImp"></canvas></div></div>
  <div class="dv-card"><div class="dv-card-header">Dépendance partielle <span class="ml-type">Barres groupées</span></div><div class="chart-box tall"><canvas id="cRfPD"></canvas></div></div>
</div>
<div class="dv-card" style="padding:12px;margin-top:12px"><div class="dv-card-header">Arbre de décision (profondeur 3) <span class="ml-type">Schéma en arbre</span></div><div id="mlTree" style="overflow:auto"></div></div>
<?php endif; ?>
