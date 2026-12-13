<?php use Pharmaco\Services\StatsService; /** @var array $hs */ /** @var array $P */
if (!$hs['ok']): ?><p class="ml-warn"><?= h($hs['warnings'][0] ?? 'Indisponible.') ?></p><?php return; endif; $q = http_build_query($P['qs'] + ['section' => 'hotspots']); ?>
<div class="dv-card" style="padding:12px">
  <p style="margin:0 0 8px"><b class="ml-up"><?= fr($hs['n_up']) ?> en hausse</b> · <b class="ml-down"><?= fr($hs['n_down']) ?> en baisse</b> · <?= fr($hs['tested']) ?> testés · <?= h($hs['recent_from']) ?> → <?= h($hs['recent_to']) ?> vs <?= h($hs['prior_from']) ?> → <?= h($hs['prior_to']) ?></p>
  <div class="chart-box"><canvas id="cHot"></canvas></div>
  <div style="overflow:auto;max-height:420px;margin-top:10px"><table class="ml-tbl"><thead><tr><th>District</th><th>Région</th><th>Récents</th><th>Précédents</th><th>Rapport</th><th>p</th><th>q (BH)</th><th>Statut</th></tr></thead><tbody>
  <?php foreach (array_slice($hs['rows'], 0, 60) as $r): ?><tr><td><?= h($r['district']) ?></td><td><?= h($r['region']) ?></td><td><?= fr($r['recent']) ?></td><td><?= fr($r['prior']) ?></td><td><?= $r['ratio'] !== null ? fr($r['ratio'], 2) : ($r['recent'] > 0 ? 'nouveau' : '—') ?></td><td><?= StatsService::fmtP($r['p']) ?></td><td><?= StatsService::fmtP($r['q']) ?></td>
    <td class="<?= $r['status'] === 'en hausse' ? 'ml-up' : ($r['status'] === 'en baisse' ? 'ml-down' : '') ?>"><?= h($r['status']) ?></td></tr><?php endforeach; ?></tbody></table></div>
  <p style="margin:8px 0 0"><a class="dv-btn dv-btn-outline" href="/ml/export?<?= h($q) ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
