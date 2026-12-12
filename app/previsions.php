<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\Auth;
use Pharmaco\Services\{ServiceFactory, MpoxDataset, SymptomAnalytics, EpiAnalyticsService, ForecastService, ClassifierService, ForestService, LinearModelService, HotspotService, AssociationService, StatsService};
Auth::requireLogin();

$ctx = ServiceFactory::context([]);
$canIntimate = Auth::can('Super Admin', 'Analyste');
$g = static fn(string $k): string => isset($_GET[$k]) && is_string($_GET[$k]) ? trim($_GET[$k]) : '';
$f = []; $fc = $hs = $clf = $rf = $trend = $delay = null; $districts = []; $flt = [];
$base = in_array($g('base'), ['all', 'confirmed'], true) ? $g('base') : 'all';
$hz = max(1, min(8, (int) ($g('h') ?: 4))); $trim = in_array($g('trim'), ['0', '1', '2'], true) ? (int) $g('trim') : 1;
$regN = in_array($g('reg_n'), ['0', '12', '26'], true) ? (int) $g('reg_n') : 26; $dlog = $g('dl') === 'log'; $nTrees = in_array($g('trees'), ['50', '100', '200'], true) ? (int) $g('trees') : 100;
$out = isset(AssociationService::OUTCOMES[$g('out')]) ? $g('out') : 'hosp'; $train = $g('ml') === '1';
if ($ctx['full']) {
    $full = $ctx['full'];
    foreach (['from', 'to'] as $k) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $g($k))) { $f[$k] = $g($k); } }
    if ($g('region') !== '' && in_array($g('region'), $ctx['regions'], true)) { $f['region'] = $g('region'); }
    $districts = $full->filter(array_intersect_key($f, ['region' => 1]))->distinct('district');
    if ($g('district') !== '' && in_array($g('district'), $districts, true)) { $f['district'] = $g('district'); }
    $ds = $f ? $full->filter($f) : $full;
    $ts = (new EpiAnalyticsService($ds))->timeSeries()['weeks'];
    $fc = ForecastService::run(array_combine($ts['labels'], $ts[$base === 'confirmed' ? 'confirmed' : 'total']), $hz, $trim);
    $hsDs = isset($f['district']) ? $full->filter(array_diff_key($f, ['district' => 1])) : $ds;       // les districts se comparent entre eux : pas de filtre district
    $hs = HotspotService::run($hsDs->cases, $trim);
    $flt = array_filter(['Période (date de notification)' => ($f['from'] ?? '…') . ' → ' . ($f['to'] ?? '…'), 'Région' => $f['region'] ?? null, 'District' => $f['district'] ?? null,
        'Base' => $base === 'confirmed' ? 'cas confirmés' : 'tous les cas', 'Semaines récentes écartées' => (string) $trim, 'Fenêtre de régression (sem.)' => $regN ?: 'toutes'], fn($v) => $v !== null);
    $trend = LinearModelService::trend($fc['labels'], $fc['observed'], $regN, $hz);
    $delay = LinearModelService::delayModel($ds->cases, $dlog);
    $train = $train || in_array($g('export'), ['model', 'forest'], true);
    if ($train) { $svc = new SymptomAnalytics($ds, $canIntimate); $rowsML = $svc->statRows(); $symML = $svc->statSymptoms();
        $clf = ClassifierService::run($rowsML, $symML, $out); $rf = ForestService::run($rowsML, $symML, $out, ['trees' => $nTrees]); }
    $ex = $g('export');
    if (in_array($ex, ['forecast', 'model', 'forest', 'regression', 'hotspots'], true)) {
        error_log('[pharmaco][export] ' . json_encode(['module' => 'previsions', 'section' => $ex, 'format' => 'csv', 'user' => Auth::user(), 'role' => Auth::role(), 'filters' => $f, 'at' => date('c')], JSON_UNESCAPED_UNICODE));
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="previsions_' . $ex . '_' . date('Ymd') . '.csv"'); header('X-Content-Type-Options: nosniff');
        echo match ($ex) { 'forecast' => ForecastService::csv($fc, $flt, (string) Auth::user()), 'forest' => ForestService::csv($rf, $flt, (string) Auth::user()), 'regression' => LinearModelService::csv($trend, $delay, $flt, (string) Auth::user()), 'model' => ClassifierService::csv($clf, $flt, (string) Auth::user()), default => HotspotService::csv($hs, $flt, (string) Auth::user()) }; exit;
    }
}
$page_title = 'Prévisions & machine learning'; $active_page = 'previsions';
$pc = static fn(?float $v, int $d = 1): string => $v === null ? '—' : fr($v * 100, $d) . ' %';
include __DIR__ . '/_layout.php';
?>
<style>
  .ml-note{border-left:4px solid #b45309;background:#fffbeb;padding:10px 14px;font-size:.84rem;margin-bottom:14px}
  .ml-tbl{width:100%;border-collapse:collapse;font-size:.84rem}.ml-tbl th,.ml-tbl td{padding:6px 8px;border-bottom:1px solid #e3e7ee;text-align:left;vertical-align:top}
  .ml-tbl thead th{background:#eef4fb;color:#1e3a5f;border-bottom:2px solid #bfd3ea}.ml-tbl tbody tr:nth-child(even){background:#f8fafc}
  .ml-k1{border-top:4px solid #0f6cbd}.ml-k2{border-top:4px solid #e3742f}.ml-k3{border-top:4px solid #16a34a}.ml-k4{border-top:4px solid #7c3aed}.ml-kpi{font-size:1.6rem;font-weight:700}
  .ml-up{color:#b91c1c;font-weight:600}.ml-down{color:#15803d;font-weight:600}.ml-best{background:#ecfdf5 !important;font-weight:600}
  .ml-bar{display:inline-block;height:8px;background:#0f6cbd;border-radius:4px;vertical-align:middle}
  .ml-type{display:inline-block;margin-left:8px;padding:1px 8px;border-radius:999px;background:#e0e7ff;color:#3730a3;font-size:.7rem;font-weight:600;vertical-align:middle;white-space:nowrap}
  .ml-how{color:#64748b;font-size:.78rem;margin:6px 2px 0}
  #mlTree svg,#mlCoef svg,#mlCoefD svg{width:100%;height:auto}
  .ml-warn{color:#92400e;font-size:.84rem;margin:4px 0}
  .ml-sc label{display:flex;gap:6px;align-items:center;font-size:.84rem;margin:3px 0}
</style>
<?php if (!$fc): ?><div class="dv-alert dv-alert-error"><?= h($ctx['error'] ?? 'Données indisponibles.') ?></div><?php else: ?>
<form class="dv-card filters" method="get" style="padding:14px">
  <div><label for="from">Du</label><input class="dv-input" type="date" id="from" name="from" value="<?= h($f['from'] ?? '') ?>"></div>
  <div><label for="to">Au</label><input class="dv-input" type="date" id="to" name="to" value="<?= h($f['to'] ?? '') ?>"></div>
  <div><label for="region">Région</label><select class="dv-select" id="region" name="region"><option value="">Toutes</option><?php foreach ($ctx['regions'] as $r): ?><option <?= ($f['region'] ?? '') === $r ? 'selected' : '' ?>><?= h($r) ?></option><?php endforeach; ?></select></div>
  <div><label for="district">District</label><select class="dv-select" id="district" name="district"><option value="">Tous</option><?php foreach ($districts as $d): ?><option <?= ($f['district'] ?? '') === $d ? 'selected' : '' ?>><?= h($d) ?></option><?php endforeach; ?></select></div>
  <div><label for="base">Cas comptés</label><select class="dv-select" id="base" name="base"><option value="all" <?= $base === 'all' ? 'selected' : '' ?>>Tous les cas</option><option value="confirmed" <?= $base === 'confirmed' ? 'selected' : '' ?>>Confirmés</option></select></div>
  <div><label for="h">Horizon (semaines)</label><select class="dv-select" id="h" name="h"><?php foreach ([2, 4, 6, 8] as $k): ?><option <?= $hz === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></div>
  <div><label for="trim">Semaines récentes écartées</label><select class="dv-select" id="trim" name="trim"><?php foreach ([0, 1, 2] as $k): ?><option <?= $trim === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></div>
  <div><label for="reg_n">Fenêtre de régression</label><select class="dv-select" id="reg_n" name="reg_n"><?php foreach (['12' => '12 dernières sem.', '26' => '26 dernières sem.', '0' => 'Toutes les semaines'] as $k => $l): ?><option value="<?= $k ?>" <?= (string) $regN === (string) $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  <div><label for="dl">Délai : échelle</label><select class="dv-select" id="dl" name="dl"><option value="raw">Jours</option><option value="log" <?= $dlog ? 'selected' : '' ?>>ln(1 + jours)</option></select></div>
  <div><label for="trees">Arbres de la forêt</label><select class="dv-select" id="trees" name="trees"><?php foreach ([50, 100, 200] as $k): ?><option <?= $nTrees === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></div>
  <button class="dv-btn dv-btn-primary">Actualiser</button><?php if ($f || $_GET): ?><a class="dv-btn dv-btn-outline" href="previsions.php">Réinitialiser</a><?php endif; ?>
</form>

<div class="ml-note" role="note"><b>Outils d'aide à l'anticipation, pas des prédictions certaines ni des outils diagnostiques.</b> Les prévisions prolongent des tendances passées ; elles ne savent pas anticiper une intervention, une flambée ou un changement de notification. Les données récentes sont souvent incomplètes (retard de notification) : la ou les dernières semaines sont écartées par défaut. Toutes les sorties sont des agrégats.</div>

<h3 class="dv-section-title">1. Prévision du nombre de cas par semaine</h3>
<?php if (!$fc['ok']): ?><div class="dv-card" style="padding:14px"><?php foreach ($fc['warnings'] as $w): ?><p class="ml-warn" style="margin:0"><?= h($w) ?></p><?php endforeach; ?></div>
<?php else: $B = $fc['models'][$fc['best']]; $G = $fc['growth']; ?>
<div class="grid g4" style="margin-bottom:16px">
  <div class="dv-card ml-k1"><div class="muted">Cas prévus (<?= $hz ?> prochaines sem.)</div><div class="ml-kpi"><?= fr($fc['sum_next']) ?></div><div class="muted">modèle retenu : <?= h($B['label']) ?></div></div>
  <div class="dv-card ml-k2"><div class="muted">Tendance (6 dernières sem.)</div><div class="ml-kpi" style="font-size:1.2rem"><?= $G['trend'] === 'hausse' ? '<span class="ml-up">En hausse</span>' : ($G['trend'] === 'baisse' ? '<span class="ml-down">En baisse</span>' : 'Stable / indéterminée') ?></div><div class="muted"><?= ($G['pct'] >= 0 ? '+' : '') . fr($G['pct'], 1) ?> % / sem. (IC95 % <?= fr($G['lo'], 1) ?> ; <?= fr($G['hi'], 1) ?>)</div></div>
  <div class="dv-card ml-k3"><div class="muted"><?= $G['double'] !== null ? 'Temps de doublement' : ($G['half'] !== null ? 'Temps de division par 2' : 'Temps de doublement') ?></div><div class="ml-kpi"><?= $G['double'] !== null ? fr($G['double'], 1) . ' sem.' : ($G['half'] !== null ? fr($G['half'], 1) . ' sem.' : '—') ?></div><div class="muted">d'après la tendance log-linéaire (Poisson)</div></div>
  <div class="dv-card ml-k4"><div class="muted">Erreur moyenne en backtest</div><div class="ml-kpi"><?= fr($B['mae'], 1) ?> <span style="font-size:.9rem">cas/sem.</span></div><div class="muted">MAE sur <?= $fc['origins'] ?> origines × 4 horizons</div></div>
</div>
<?php foreach ($fc['warnings'] as $w): ?><p class="ml-warn">⚠ <?= h($w) ?></p><?php endforeach; ?>
<div class="dv-card"><div class="dv-card-header">Cas observés et prévus (bandes : intervalles empiriques à 80 % et 95 %)</div><div class="chart-box tall"><canvas id="cFc"></canvas></div></div>
<div class="grid g2" style="margin-top:16px;align-items:start">
  <div class="dv-card" style="padding:12px"><div class="dv-card-header">Prévisions détaillées</div><div style="overflow:auto"><table class="ml-tbl"><thead><tr><th>Semaine</th><th>Prévu</th><th>IC 80 %</th><th>IC 95 %</th></tr></thead><tbody>
    <?php foreach ($fc['forecast'] as $r): ?><tr><td><?= h($r['week']) ?></td><td><b><?= fr($r['point'], 1) ?></b></td><td><?= fr($r['lo80'], 0) ?> – <?= fr($r['hi80'], 0) ?></td><td><?= fr($r['lo95'], 0) ?> – <?= fr($r['hi95'], 0) ?></td></tr><?php endforeach; ?></tbody></table></div>
    <p class="muted" style="margin-bottom:0"><a class="dv-btn dv-btn-outline" href="previsions.php?<?= h(http_build_query($f + ['base' => $base, 'h' => $hz, 'trim' => $trim, 'export' => 'forecast'])) ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
  <div class="dv-card" style="padding:12px"><div class="dv-card-header">Comparaison des modèles (backtest en origine glissante)</div><div style="overflow:auto"><table class="ml-tbl"><thead><tr><th>Modèle</th><th>MAE</th><th>RMSE</th><th>sMAPE</th></tr></thead><tbody>
    <?php foreach ($fc['models'] as $k => $m): ?><tr class="<?= $k === $fc['best'] ? 'ml-best' : '' ?>"><td><?= h($m['label']) ?><?= $k === $fc['best'] ? ' ✓' : '' ?></td><td><?= fr($m['mae'], 1) ?></td><td><?= fr($m['rmse'], 1) ?></td><td><?= fr($m['smape'], 0) ?> %</td></tr><?php endforeach; ?></tbody></table></div>
    <p class="muted" style="margin-bottom:0">Pour chaque origine, le modèle n'utilise que les semaines passées et prédit 1 à 4 semaines plus loin ; les erreurs sont comparées aux cas réellement observés. Le modèle retenu est celui de plus faible MAE ; ses erreurs servent à bâtir les intervalles. Au-delà de 4 semaines, les intervalles sont élargis (×√(h/4)) sans validation : lecture très prudente.</p></div>
</div>
<?php endif; ?>

<h3 class="dv-section-title">2. Districts en hausse</h3>
<?php if (!$hs['ok']): ?><div class="dv-card" style="padding:14px"><p class="ml-warn" style="margin:0"><?= h($hs['warnings'][0] ?? 'Indisponible.') ?></p></div>
<?php else: ?>
<div class="dv-card" style="padding:12px;margin-bottom:16px">
  <p style="margin:0 0 8px"><b><?= fr($hs['n_up']) ?></b> district(s) en hausse, <b><?= fr($hs['n_down']) ?></b> en baisse parmi <?= fr($hs['tested']) ?> testés. Fenêtre récente <b><?= h($hs['recent_from']) ?> → <?= h($hs['recent_to']) ?></b> contre <?= h($hs['prior_from']) ?> → <?= h($hs['prior_to']) ?>.</p>
  <div class="chart-box"><canvas id="cHot"></canvas></div>
  <div style="overflow:auto;max-height:430px;margin-top:10px"><table class="ml-tbl"><thead><tr><th>District</th><th>Région</th><th>Récents</th><th>Précédents</th><th>Rapport</th><th>p exact</th><th>q (BH)</th><th>Statut</th></tr></thead><tbody>
  <?php foreach (array_slice($hs['rows'], 0, 60) as $r): ?><tr><td><?= h($r['district']) ?></td><td><?= h($r['region']) ?></td><td><?= fr($r['recent']) ?></td><td><?= fr($r['prior']) ?></td><td><?= $r['ratio'] !== null ? fr($r['ratio'], 2) : ($r['recent'] > 0 ? 'nouveau' : '—') ?></td><td><?= StatsService::fmtP($r['p']) ?></td><td><?= StatsService::fmtP($r['q']) ?></td>
    <td class="<?= $r['status'] === 'en hausse' ? 'ml-up' : ($r['status'] === 'en baisse' ? 'ml-down' : '') ?>"><?= h($r['status']) ?></td></tr><?php endforeach; ?></tbody></table></div>
  <p class="muted" style="margin:8px 0 0">Test binomial exact (hypothèse nulle : autant de cas récents que précédents), corrigé par Benjamini-Hochberg ; district testé si ≥ <?= HotspotService::MIN_TOTAL ?> cas sur les 8 semaines ; « en hausse » exige q &lt; 0,05 et ≥ <?= HotspotService::MIN_RECENT ?> cas récents. Si le niveau récent se maintenait, le district compterait environ autant de cas sur les 4 semaines suivantes (colonne « Récents »). Ne tient pas compte de la population ni du retard de notification.
    <a class="dv-btn dv-btn-outline" href="previsions.php?<?= h(http_build_query($f + ['base' => $base, 'h' => $hz, 'trim' => $trim, 'export' => 'hotspots'])) ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
<?php endif; ?>

<h3 class="dv-section-title">3. Régression linéaire</h3>
<?php if (!$trend['ok']): ?><div class="dv-card" style="padding:14px"><?php foreach ($trend['warnings'] as $w): ?><p class="ml-warn" style="margin:0"><?= h($w) ?></p><?php endforeach; ?></div>
<?php else: $TF = $trend['fit']; $c1 = $TF['coef'][1]; ?>
<div class="grid g4" style="margin-bottom:12px">
  <div class="dv-card ml-k1"><div class="muted">Pente (cas par semaine, par semaine)</div><div class="ml-kpi"><?= ($c1['beta'] >= 0 ? '+' : '') . fr($c1['beta'], 2) ?></div><div class="muted">IC95 % <?= fr($c1['lo'], 2) ?> ; <?= fr($c1['hi'], 2) ?> · p <?= StatsService::fmtP($c1['p']) ?></div></div>
  <div class="dv-card ml-k2"><div class="muted">R² / R² ajusté</div><div class="ml-kpi"><?= fr($TF['r2'], 2) ?> <span style="font-size:.9rem">/ <?= fr($TF['r2_adj'], 2) ?></span></div><div class="muted">part de la variation expliquée par la droite</div></div>
  <div class="dv-card ml-k3"><div class="muted">Erreur résiduelle (RMSE)</div><div class="ml-kpi"><?= fr($TF['rmse'], 1) ?> <span style="font-size:.9rem">cas</span></div><div class="muted"><?= $trend['n'] ?> semaines · F p <?= StatsService::fmtP($TF['F_p']) ?></div></div>
  <div class="dv-card ml-k4"><div class="muted">Durbin-Watson</div><div class="ml-kpi"><?= $TF['dw'] !== null ? fr($TF['dw'], 2) : '—' ?></div><div class="muted">≈ 2 : résidus indépendants ; &lt; 1,5 : autocorrélés</div></div>
</div>
<?php foreach ($trend['warnings'] as $w): ?><p class="ml-warn">⚠ <?= h($w) ?></p><?php endforeach; ?>
<div class="dv-card"><div class="dv-card-header">Tendance linéaire des cas par semaine <span class="ml-type">Nuage de points + droite + bandes</span></div><div class="chart-box tall"><canvas id="cReg"></canvas></div>
  <p class="ml-how">Points noirs = cas observés ; droite orange = modèle ; bande bleue foncée = IC95 % de la droite ; bande claire = intervalle de prédiction à 95 % d'une semaine individuelle ; zone de droite = prolongement (indicatif).</p></div>
<div class="grid g2" style="margin-top:16px;align-items:start">
  <div class="dv-card"><div class="dv-card-header">Résidus vs valeurs ajustées <span class="ml-type">Nuage de points</span></div><div class="chart-box"><canvas id="cRegRes"></canvas></div><p class="ml-how">Un nuage sans structure autour de 0 est bon signe ; une courbure ou un entonnoir signale une relation non linéaire ou une variance non constante.</p></div>
  <div class="dv-card"><div class="dv-card-header">Diagramme quantile-quantile des résidus <span class="ml-type">Q-Q plot</span></div><div class="chart-box"><canvas id="cRegQQ"></canvas></div><p class="ml-how">Points alignés sur la diagonale = résidus proches d'une loi normale (hypothèse des IC et p-values).</p></div>
</div>
<?php endif; ?>

<div class="dv-card" style="padding:12px;margin-top:16px"><div class="dv-card-header">Régression linéaire multiple : délai entre début des signes et notification <?= $delay['ok'] && $dlog ? '(ln(1 + jours))' : '(jours)' ?></div>
<?php if (!$delay['ok']): ?><?php foreach ($delay['warnings'] as $w): ?><p class="ml-warn" style="margin:0"><?= h($w) ?></p><?php endforeach; ?>
<?php else: $DF = $delay['fit']; ?>
  <p style="margin:0 0 8px"><b><?= fr($DF['n']) ?></b> dossiers complets · R² = <b><?= fr($DF['r2'], 3) ?></b> (ajusté <?= fr($DF['r2_adj'], 3) ?>) · F p <?= StatsService::fmtP($DF['F_p']) ?> · RMSE <?= fr($DF['rmse'], 2) ?> · Durbin-Watson <?= fr($DF['dw'], 2) ?> · exclus : <?= h(implode(', ', array_map(fn($k, $v) => $v . ' ' . $k, array_keys($delay['excluded']), $delay['excluded']))) ?>.</p>
  <?php foreach ($delay['warnings'] as $w): ?><p class="ml-warn">⚠ <?= h($w) ?></p><?php endforeach; ?>
  <div class="grid g2" style="align-items:start"><div><div style="overflow:auto"><table class="ml-tbl"><thead><tr><th>Variable</th><th>Coef.</th><th>IC95 %</th><th>p</th><th>VIF</th></tr></thead><tbody>
    <?php foreach ($DF['coef'] as $i => $c): ?><tr><td><?= h($c['name']) ?></td><td><b><?= fr($c['beta'], 3) ?></b></td><td><?= fr($c['lo'], 2) ?> ; <?= fr($c['hi'], 2) ?></td><td><?= StatsService::fmtP($c['p']) ?></td><td><?= $i > 0 && isset($DF['vif'][$i - 1]) && $DF['vif'][$i - 1] !== null ? fr($DF['vif'][$i - 1], 2) : '—' ?></td></tr><?php endforeach; ?></tbody></table></div>
    <p class="ml-how">Coefficient = variation moyenne <?= $dlog ? 'de ln(1 + délai)' : 'du délai (jours)' ?> pour +1 unité (toutes autres variables égales). VIF &gt; 5 : variables fortement liées entre elles (estimations instables). <a class="dv-btn dv-btn-outline" href="previsions.php?<?= h(http_build_query($f + ['base' => $base, 'h' => $hz, 'trim' => $trim, 'reg_n' => $regN, 'dl' => $dlog ? 'log' : 'raw', 'export' => 'regression'])) ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
    <div><div class="dv-card-header" style="margin-top:0">Coefficients et IC95 % <span class="ml-type">Diagramme en forêt</span></div><div id="mlCoefD"></div></div></div>
  <div class="grid g3" style="margin-top:12px;align-items:start">
    <div><div class="dv-card-header">Observé vs prédit <span class="ml-type">Nuage de points</span></div><div class="chart-box"><canvas id="cDlObs"></canvas></div></div>
    <div><div class="dv-card-header">Résidus vs ajustés <span class="ml-type">Nuage de points</span></div><div class="chart-box"><canvas id="cDlRes"></canvas></div></div>
    <div><div class="dv-card-header">Normalité des résidus <span class="ml-type">Q-Q plot</span></div><div class="chart-box"><canvas id="cDlQQ"></canvas></div></div></div>
  <p class="ml-how">Observé vs prédit : plus les points collent à la diagonale, meilleur est l'ajustement. Un R² faible signifie que ces variables n'expliquent qu'une petite part des différences de délai.</p>
<?php endif; ?></div>

<h3 class="dv-section-title">4. Modèles de classification : régression logistique et forêt aléatoire</h3>
<form class="dv-card filters" method="get" style="padding:14px;margin-bottom:12px">
  <?php foreach ($f + ['base' => $base, 'h' => $hz, 'trim' => $trim, 'reg_n' => $regN, 'dl' => $dlog ? 'log' : 'raw', 'trees' => $nTrees] as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?><input type="hidden" name="ml" value="1">
  <div><label for="out">Issue à estimer</label><select class="dv-select" id="out" name="out"><?php foreach (AssociationService::OUTCOMES as $k => $o): ?><option value="<?= $k ?>" <?= $out === $k ? 'selected' : '' ?>><?= h($o[0]) ?></option><?php endforeach; ?></select></div>
  <button class="dv-btn dv-btn-primary"><i class="bi bi-cpu"></i> Entraîner et évaluer les modèles</button>
  <span class="muted" style="align-self:center">Régression logistique pénalisée (validation croisée <?= ClassifierService::FOLDS ?> plis × <?= ClassifierService::REPEATS ?>) et forêt aléatoire de <?= $nTrees ?> arbres (évaluation hors sac) — calcul à la demande, quelques secondes.</span>
</form>
<?php if ($clf): ?>
  <?php foreach ($clf['warnings'] as $w): ?><p class="ml-warn">⚠ <?= h($w) ?></p><?php endforeach; ?>
  <?php if ($clf['ok']): $T = $clf['threshold']; ?>
  <div class="grid g4" style="margin-bottom:16px">
    <div class="dv-card ml-k1"><div class="muted">AUC hors échantillon</div><div class="ml-kpi"><?= fr($clf['auc'], 2) ?></div><div class="muted">IC95 % <?= fr($clf['auc_ci']['lo'], 2) ?> – <?= fr($clf['auc_ci']['hi'], 2) ?> ; 0,5 = hasard</div></div>
    <div class="dv-card ml-k2"><div class="muted">AUC « âge seul »</div><div class="ml-kpi"><?= fr($clf['auc_age'], 2) ?></div><div class="muted">référence simple à battre</div></div>
    <div class="dv-card ml-k3"><div class="muted">Score de Brier</div><div class="ml-kpi"><?= fr($clf['brier'], 3) ?></div><div class="muted">référence (prévalence seule) : <?= fr($clf['brier_ref'], 3) ?> ; gain <?= $clf['brier_skill'] !== null ? fr($clf['brier_skill'] * 100, 1) . ' %' : '—' ?></div></div>
    <div class="dv-card ml-k4"><div class="muted">Dossiers / événements</div><div class="ml-kpi"><?= fr($clf['n']) ?> / <?= fr($clf['events']) ?></div><div class="muted"><?= h($clf['outcome_label']) ?> : <?= $pc($clf['prevalence']) ?> ; <?= $clf['p'] ?> variables</div></div>
  </div>
  <div class="grid g2" style="align-items:start">
    <div class="dv-card"><div class="dv-card-header">Calibration (déciles de risque prédit, hors échantillon)</div><div class="chart-box"><canvas id="cCal"></canvas></div></div>
    <div class="dv-card"><div class="dv-card-header">Importance par permutation (baisse d'AUC hors échantillon)</div><div class="chart-box tall"><canvas id="cImp"></canvas></div></div>
  </div>
  <div class="dv-card" style="padding:12px;margin-top:16px"><div class="dv-card-header">Seuil de décision de Youden (illustratif)</div>
    <p style="margin:0">Au seuil de risque <b><?= $pc($T['t']) ?></b> : sensibilité <b><?= $pc($T['sens']) ?></b>, spécificité <b><?= $pc($T['spec']) ?></b>, VPP <b><?= $pc($T['ppv']) ?></b>, VPN <b><?= $pc($T['npv']) ?></b> (<?= fr($T['tp']) ?> VP, <?= fr($T['fp']) ?> FP, <?= fr($T['tn']) ?> VN, <?= fr($T['fn']) ?> FN). Les valeurs prédictives dépendent de la prévalence locale.</p></div>
  <div class="dv-card" style="padding:12px;margin-top:16px"><div class="dv-card-header">Odds ratios du modèle (ajustés les uns sur les autres)</div><div style="overflow:auto"><table class="ml-tbl"><thead><tr><th>Variable</th><th>Fréquence</th><th>OR</th><th>IC95 % (approx.)</th></tr></thead><tbody>
    <?php foreach ($clf['coef'] as $c): ?><tr><td><?= h($c['label']) ?></td><td><?= $pc($c['prev'], 0) ?></td><td><b><?= StatsService::fmtNum($c['or']) ?></b></td><td><?= StatsService::fmtNum($c['lo']) ?> – <?= StatsService::fmtNum($c['hi']) ?></td></tr><?php endforeach; ?></tbody></table></div>
    <p class="muted" style="margin:8px 0 0">Coefficients pénalisés (rétrécis vers 0) : les IC de Wald sont approximatifs. « Non renseigné » et « signe non mentionné » ne signifient pas « absent ». Association ≠ causalité. <a class="dv-btn dv-btn-outline" href="previsions.php?<?= h(http_build_query($f + ['base' => $base, 'h' => $hz, 'trim' => $trim, 'out' => $out, 'export' => 'model'])) ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
  <?php if ($clf['useful']): ?>
  <div class="dv-card ml-sc" style="padding:12px;margin-top:16px"><div class="dv-card-header">Scénario exploratoire (non diagnostique)</div>
    <p class="muted" style="margin-top:0">Risque estimé par le modèle pour un profil type. Affiché car l'IC95 % de l'AUC exclut 0,5 ; il ne remplace pas le jugement clinique.</p>
    <div id="mlScen" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:2px 16px"></div>
    <p style="margin:10px 0 0">Risque estimé : <b id="mlRisk" style="font-size:1.3rem">—</b> <span class="muted">(prévalence dans les données : <?= $pc($clf['prevalence']) ?>)</span></p></div>
  <?php endif; ?>
  <script>window.ML_CLF=<?= json_js(['cal' => $clf['calibration'], 'imp' => array_slice($clf['importance'], 0, 10), 'coef' => $clf['coef'], 'roc' => $clf['roc'], 'b0' => $clf['intercept'], 'useful' => $clf['useful']]) ?>;</script>
  <?php endif; ?>
<?php endif; ?>

<?php if ($rf): ?>
  <?php foreach ($rf['warnings'] as $w): ?><p class="ml-warn">⚠ Forêt : <?= h($w) ?></p><?php endforeach; ?>
  <?php if ($rf['ok']): ?>
  <h4 style="margin:18px 0 8px">Forêt aléatoire (<?= $rf['params']['trees'] ?> arbres, profondeur ≤ <?= $rf['params']['depth'] ?>, <?= $rf['params']['mtry'] ?> variables testées par nœud)</h4>
  <div class="dv-card" style="padding:12px;margin-bottom:16px"><div class="dv-card-header">Comparaison des modèles (toujours sur des dossiers non vus)</div><div style="overflow:auto"><table class="ml-tbl"><thead><tr><th>Modèle</th><th>Évaluation</th><th>AUC</th><th>IC95 %</th><th>Brier</th></tr></thead><tbody>
    <?php if ($clf && $clf['ok']): ?><tr><td>Régression logistique (L2)</td><td>validation croisée 5×3</td><td><b><?= fr($clf['auc'], 3) ?></b></td><td><?= fr($clf['auc_ci']['lo'], 2) ?> – <?= fr($clf['auc_ci']['hi'], 2) ?></td><td><?= fr($clf['brier'], 3) ?></td></tr>
    <tr><td>Âge seul (logistique)</td><td>validation croisée 5×3</td><td><?= fr($clf['auc_age'], 3) ?></td><td>—</td><td>—</td></tr><?php endif; ?>
    <tr class="ml-best"><td>Forêt aléatoire</td><td>hors sac (OOB)</td><td><b><?= fr($rf['auc'], 3) ?></b></td><td><?= fr($rf['auc_ci']['lo'], 2) ?> – <?= fr($rf['auc_ci']['hi'], 2) ?></td><td><?= fr($rf['brier'], 3) ?></td></tr>
    <tr><td>Référence (prévalence seule)</td><td>—</td><td>0,500</td><td>—</td><td><?= fr($rf['brier_ref'], 3) ?></td></tr></tbody></table></div>
    <p class="ml-how">Un écart d'AUC inférieur à ~0,03 entre deux modèles est du même ordre que l'incertitude de l'estimation : ne pas conclure que l'un « bat » l'autre. Une forêt n'est utile que si elle fait nettement mieux que la régression logistique, plus simple et plus lisible.</p></div>
  <div class="grid g2" style="align-items:start">
    <div class="dv-card"><div class="dv-card-header">Courbes ROC <span class="ml-type">Courbes</span></div><div class="chart-box"><canvas id="cRoc"></canvas></div><p class="ml-how">Plus la courbe monte vers le coin supérieur gauche, mieux le modèle sépare les cas ; la diagonale = hasard (AUC 0,5).</p></div>
    <div class="dv-card"><div class="dv-card-header">Calibration de la forêt (hors sac) <span class="ml-type">Points reliés vs diagonale</span></div><div class="chart-box"><canvas id="cRfCal"></canvas></div><p class="ml-how">Si les points suivent la diagonale, un risque prédit de 20 % correspond bien à ~20 % d'événements observés.</p></div>
    <div class="dv-card"><div class="dv-card-header">Importance des variables <span class="ml-type">Barres horizontales</span></div><div class="chart-box tall"><canvas id="cRfImp"></canvas></div><p class="ml-how">Barre violette : hausse de l'erreur quand la variable est permutée sur les dossiers hors sac (plus fiable). Barre grise : part de réduction d'impureté (MDI, biaisée vers les variables fréquentes).</p></div>
    <div class="dv-card"><div class="dv-card-header">Dépendance partielle <span class="ml-type">Barres groupées</span></div><div class="chart-box"><canvas id="cRfPD"></canvas></div><p class="ml-how">Risque moyen prédit quand la variable est forcée à « absente » puis « présente », tout le reste inchangé. Effet moyen du modèle, pas un effet causal.</p></div>
  </div>
  <div class="dv-card" style="padding:12px;margin-top:16px"><div class="dv-card-header">Arbre de décision illustratif (profondeur 3) <span class="ml-type">Schéma en arbre</span></div><div id="mlTree" style="overflow:auto"></div>
    <p class="ml-how">Un arbre unique pour comprendre le principe : chaque case indique le nombre de dossiers (n) et la fréquence de l'issue ; on suit « non » (à gauche) ou « oui » (à droite) selon la variable. La forêt en combine <?= $rf['params']['trees'] ?> versions aléatoires, plus précises mais moins lisibles. <a class="dv-btn dv-btn-outline" href="previsions.php?<?= h(http_build_query($f + ['base' => $base, 'h' => $hz, 'trim' => $trim, 'out' => $out, 'trees' => $nTrees, 'export' => 'forest'])) ?>"><i class="bi bi-filetype-csv"></i> CSV</a></p></div>
  <script>window.ML_RF=<?= json_js(['roc' => $rf['roc'], 'cal' => $rf['calibration'], 'imp' => array_slice($rf['importance'], 0, 10), 'pd' => $rf['pd'], 'tree' => $rf['tree']]) ?>;</script>
  <?php endif; ?>
<?php endif; ?>

<h3 class="dv-section-title">5. Limites à garder en tête</h3>
<div class="dv-card" style="padding:14px;margin-bottom:16px"><ul style="margin:0;padding-left:20px;font-size:.86rem;line-height:1.55">
  <li>Les prévisions reposent sur la date de notification et supposent que le comportement récent se prolonge ; elles ne sont pas des projections officielles.</li>
  <li>Le backtest mesure l'erreur réelle du passé : si elle est grande par rapport au niveau des cas, la prévision est peu utile même si elle paraît lisse.</li>
  <li>Le modèle de classification est évalué <b>uniquement sur des dossiers qu'il n'a pas vus</b> (validation croisée). Une AUC proche de l'AUC « âge seul » signifie que les autres variables apportent peu.</li>
  <li>Hospitalisation et décès traitent « non renseigné » comme « non » ; les dossiers sans description clinique ont tous leurs signes à « non mentionné ».</li>
  <li>La régression linéaire de tendance suppose une relation en droite et des résidus indépendants, rarement vrais pour une épidémie : à lire comme un résumé descriptif de la pente, pas comme une prévision.</li>
  <li>La forêt aléatoire peut mémoriser le bruit sur de petits effectifs ; seule son évaluation hors sac compte. Elle capte des interactions que la logistique ignore mais ne donne pas d'odds ratios.</li>
  <li>Pas de taux de reproduction (Rt) ni de rapport de risque instantané : aucune donnée de suivi ni de temps de génération n'est disponible dans la base.</li>
</ul></div>
<script src="vendor/chart.umd.js"></script>
<script>window.ML_FC=<?= json_js($fc['ok'] ? ['labels' => $fc['labels'], 'obs' => $fc['observed'], 'fc' => $fc['forecast'], 'trim' => $trim] : null) ?>;window.ML_HOT=<?= json_js($hs['ok'] ? array_map(fn($r) => ['d' => $r['district'], 'r' => $r['recent'], 'p' => $r['prior']], array_slice($hs['rows'], 0, 12)) : []) ?>;</script>
<script>window.ML_REG=<?= json_js(['trend' => $trend['ok'] ? (function () use ($trend) { $F = $trend['fit']; $m = $trend['n']; return ['obs' => $trend['obs'], 'labels' => $trend['labels'], 'line' => $trend['line'],
    'res' => array_map(null, $F['fitted'], $F['resid']), 'qq' => $F['qq']]; })() : null,
    'delay' => $delay['ok'] ? (function () use ($delay) { $F = $delay['fit']; $n = count($F['fitted']); $st = max(1, (int) ceil($n / 500)); $o = ['coef' => array_slice($F['coef'], 1), 'obs' => [], 'res' => [], 'qq' => []];
        for ($i = 0; $i < $n; $i += $st) { $o['obs'][] = [$F['fitted'][$i], $F['fitted'][$i] + $F['resid'][$i]]; $o['res'][] = [$F['fitted'][$i], $F['resid'][$i]]; }
        $qs = max(1, (int) ceil($n / 500)); foreach ($F['qq'] as $i => $q) { if ($i % $qs === 0) { $o['qq'][] = [$q['q'], $q['r']]; } } return $o; })() : null, 'log' => $dlog]) ?>;</script>
<script src="js/previsions.js"></script>
<?php endif; ?>
<?php include __DIR__ . '/_footer.php'; ?>
