<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\Auth;
use Pharmaco\Services\{ServiceFactory, MpoxDataset, SymptomAnalytics, AssociationService, StatsService};
Auth::requireLogin();

$ctx = ServiceFactory::context([]);
$canIntimate = Auth::can('Super Admin', 'Analyste');     // signes génitaux / anaux : réservés à ces rôles
$g = static fn(string $k): string => isset($_GET[$k]) && is_string($_GET[$k]) ? trim($_GET[$k]) : '';
$f = []; $res = null; $ds = null; $districts = []; $flt = [];
if ($ctx['full']) {
    $full = $ctx['full'];
    foreach (['from', 'to'] as $k) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $g($k))) { $f[$k] = $g($k); } }
    if ($g('region') !== '' && in_array($g('region'), $ctx['regions'], true)) { $f['region'] = $g('region'); }
    $inRegion = $full->filter(array_intersect_key($f, ['region' => 1]));
    $districts = $inRegion->distinct('district');
    if ($g('district') !== '' && in_array($g('district'), $districts, true)) { $f['district'] = $g('district'); }
    if (in_array($g('status'), ['confirmed', 'probable', 'suspect', 'negative'], true)) { $f['status'] = $g('status'); }
    if (in_array($g('age_group'), MpoxDataset::AGE_GROUPS, true)) { $f['age_group'] = $g('age_group'); }
    if (in_array($g('sex'), ['M', 'F'], true)) { $f['sex'] = $g('sex'); }
    $ds = $f ? $full->filter($f) : $full;
    $svc = new SymptomAnalytics($ds, $canIntimate);
    $res = $svc->build($g('map') ?: 'eruption');
    $so = isset(AssociationService::OUTCOMES[$g('so')]) ? $g('so') : 'hosp';
    $stats = AssociationService::compute($svc->statRows(), $svc->statSymptoms(), $so, 'none', 'signs');
    $statusLab = ['confirmed' => 'Confirmé', 'probable' => 'Probable', 'suspect' => 'Suspect', 'negative' => 'Négatif'];
    $flt = array_filter([
        'Période (date de notification)' => ($f['from'] ?? '…') . ' → ' . ($f['to'] ?? '…'), 'Région' => $f['region'] ?? null, 'District' => $f['district'] ?? null,
        'Statut' => isset($f['status']) ? $statusLab[$f['status']] : null, 'Tranche d\'âge' => $f['age_group'] ?? null, 'Sexe' => isset($f['sex']) ? ($f['sex'] === 'M' ? 'Hommes' : 'Femmes') : null,
    ], fn($v) => $v !== null);
}

// ── Export CSV (agrégats uniquement) et journalisation des exports (CSV / PDF) ──
$exp = $g('export');
if ($res && ($exp === 'csv' || $exp === 'pdflog')) {
    $section = preg_replace('/[^a-z]/', '', $g('section'));
    error_log('[pharmaco][export] ' . json_encode(['module' => 'symptomes', 'format' => $exp === 'csv' ? 'csv' : 'pdf', 'section' => $section, 'user' => Auth::user(), 'role' => Auth::role(), 'filters' => $f, 'intimate' => $canIntimate, 'at' => date('c')], JSON_UNESCAPED_UNICODE));
    if ($exp === 'pdflog') { http_response_code(204); exit; }
    $csv = $section === 'stats' ? AssociationService::csv($stats, $flt, (string) Auth::user()) : SymptomAnalytics::csv($res, $section, $flt, (string) Auth::user());
    if ($csv === '') { http_response_code(400); exit('Section inconnue'); }
    header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="symptomes_' . $section . '_' . date('Ymd') . '.csv"'); header('X-Content-Type-Options: nosniff');
    echo $csv; exit;
}

$page_title = 'Symptômes & profil clinique'; $active_page = 'symptomes';
include __DIR__ . '/_layout.php';

/** « k / n (x % [IC95 % a–b]) » ou « < 5 » pour une cellule supprimée. */
function sy_cell(array $c): string {
    if ($c['sup']) { return '<span class="muted" title="Aucun dossier dans cette strate">—</span>'; }
    $p = (float) $c['pct']; $tone = $p >= 60 ? 'hi' : ($p >= 30 ? 'mid' : ($p >= 10 ? 'lo' : 'vlo'));
    return '<span class="sy-pct sy-' . $tone . '"><b>' . fr($c['pct'], 1) . ' %</b></span><span class="sy-bar"><i class="sy-' . $tone . '" style="width:' . max(1.5, min(100, $p)) . '%"></i></span><span class="muted sy-det">(' . fr($c['k']) . '/' . fr($c['n']) . ' · IC95 % ' . fr($c['lo'], 1) . '–' . fr($c['hi'], 1) . ')</span>';
}
function sy_export(string $section, array $get): string {
    return '<a class="dv-btn dv-btn-outline sy-noexp" href="symptomes.php?' . h(http_build_query(array_merge($get, ['export' => 'csv', 'section' => $section]))) . '"><i class="bi bi-filetype-csv"></i> CSV</a>';
}
$tabs = ['overview' => 'Vue d\'ensemble', 'frequency' => 'Fréquence', 'assoc' => 'Associations', 'stats' => 'Odds Ratio & p-value', 'chrono' => 'Chronologie & délais', 'lesions' => 'Lésions', 'severity' => 'Gravité & complications', 'map' => 'Carte', 'quality' => 'Qualité des données'];
?>
<style>
  .sy-tabs{display:flex;gap:4px;flex-wrap:wrap;margin:14px 0}.sy-tabs button{border:1px solid var(--border,#d6dbe3);background:transparent;color:inherit;padding:7px 12px;border-radius:6px;cursor:pointer;font:inherit;font-size:.85rem}
  .sy-tabs button[aria-selected=true]{background:var(--primary,#0f6cbd);color:#fff;border-color:transparent}
  .sy-sec{display:none}.sy-sec.on,.sy-all .sy-sec{display:block}
  .sy-warn{border-left:4px solid #b45309;padding:10px 14px;font-size:.84rem;margin-bottom:14px}
  .sy-tbl{width:100%;border-collapse:collapse;font-size:.85rem}.sy-tbl th,.sy-tbl td{padding:6px 8px;border-bottom:1px solid var(--border,#e3e7ee);text-align:left;vertical-align:top}
  .sy-sup{color:#b45309;font-weight:600}.sy-kpi{font-size:1.5rem;font-weight:700}.sy-head{display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:8px}
  .sy-printhead{display:none}.sy-all .sy-printhead{display:block}.sy-all .sy-noexp{display:none}
  .sy-tabs button{transition:all .15s;background:var(--surface,#f1f5f9);border-color:transparent;font-weight:500}.sy-tabs button:hover{background:#dbeafe;color:#1e40af}
  .sy-tabs button[aria-selected=true],.sy-tabs button[aria-selected=true]:hover{color:#fff;background:linear-gradient(135deg,#0f6cbd,#4338ca);box-shadow:0 2px 8px rgba(67,56,202,.3)}
  .sy-warn{background:#fffbeb;border-left-color:#f59e0b}
  .sy-tbl thead th{background:#eef4fb;color:#1e3a5f;font-weight:600;border-bottom:2px solid #bfd3ea;position:sticky;top:0}
  .sy-tbl tbody tr:nth-child(even){background:#f8fafc}.sy-tbl tbody tr:hover{background:#eef6ff}
  .sy-tbl td:first-child{font-weight:500}
  .sy-k1,.sy-k2,.sy-k3,.sy-k4{border-top:4px solid #0f6cbd}.sy-k2{border-top-color:#0e9f6e}.sy-k3{border-top-color:#e3742f}.sy-k4{border-top-color:#7c3aed}
  .sy-k1 .sy-kpi{color:#0f6cbd}.sy-k2 .sy-kpi{color:#0e9f6e}.sy-k3 .sy-kpi{color:#e3742f}.sy-k4 .sy-kpi{color:#7c3aed}
  .sy-pct.sy-hi{color:#b91c1c}.sy-pct.sy-mid{color:#c2410c}.sy-pct.sy-lo{color:#0f6cbd}.sy-pct.sy-vlo{color:#475569}
  .sy-bar{display:inline-block;vertical-align:middle;width:56px;height:7px;border-radius:4px;background:#e2e8f0;margin:0 6px;overflow:hidden}.sy-bar i{display:block;height:100%;border-radius:4px}
  .sy-bar i.sy-hi{background:#dc2626}.sy-bar i.sy-mid{background:#f97316}.sy-bar i.sy-lo{background:#3b82f6}.sy-bar i.sy-vlo{background:#94a3b8}
  .sy-det{display:block;font-size:.76rem;margin-top:2px}.sy-pct{display:inline-block;min-width:3.4em}
  .sy-sec .dv-section-title{border-left:4px solid #4338ca;padding-left:10px}
  .sy-or-up td:first-child{border-left:4px solid #dc2626}.sy-or-down td:first-child{border-left:4px solid #16a34a}.sy-or-ns{color:#64748b}.sy-or-up td:nth-child(6),.sy-or-down td:nth-child(6){color:#b91c1c}
  #syMap{height:520px}
</style>
<?php if ($res): $self = $f + ($g('map') ? ['map' => $g('map')] : []) + ($g('so') ? ['so' => $so] : []); $m = $res['meta']; ?>
<form class="dv-card filters" method="get" style="padding:14px">
  <div><label for="from">Du</label><input class="dv-input" type="date" id="from" name="from" value="<?= h($f['from'] ?? '') ?>"></div>
  <div><label for="to">Au</label><input class="dv-input" type="date" id="to" name="to" value="<?= h($f['to'] ?? '') ?>"></div>
  <div><label for="region">Région</label><select class="dv-select" id="region" name="region"><option value="">Toutes</option>
    <?php foreach ($ctx['regions'] as $r): ?><option <?= ($f['region'] ?? '') === $r ? 'selected' : '' ?>><?= h($r) ?></option><?php endforeach; ?></select></div>
  <div><label for="district">District</label><select class="dv-select" id="district" name="district"><option value="">Tous</option>
    <?php foreach ($districts as $d): ?><option <?= ($f['district'] ?? '') === $d ? 'selected' : '' ?>><?= h($d) ?></option><?php endforeach; ?></select></div>
  <div><label for="status">Statut du cas</label><select class="dv-select" id="status" name="status"><option value="">Tous</option>
    <?php foreach (['confirmed' => 'Confirmé', 'probable' => 'Probable', 'suspect' => 'Suspect', 'negative' => 'Négatif'] as $k => $l): ?><option value="<?= $k ?>" <?= ($f['status'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  <div><label for="age_group">Tranche d'âge</label><select class="dv-select" id="age_group" name="age_group"><option value="">Toutes</option>
    <?php foreach (MpoxDataset::AGE_GROUPS as $a): ?><option <?= ($f['age_group'] ?? '') === $a ? 'selected' : '' ?>><?= h($a) ?></option><?php endforeach; ?></select></div>
  <div><label for="sex">Sexe</label><select class="dv-select" id="sex" name="sex"><option value="">Tous</option><option value="M" <?= ($f['sex'] ?? '') === 'M' ? 'selected' : '' ?>>Hommes</option><option value="F" <?= ($f['sex'] ?? '') === 'F' ? 'selected' : '' ?>>Femmes</option></select></div>
  <button class="dv-btn dv-btn-primary">Filtrer</button><?php if ($f): ?><a class="dv-btn dv-btn-outline" href="symptomes.php">Réinitialiser</a><?php endif; ?>
</form>

<div class="sy-warn dv-card" role="note"><b>Analyse descriptive de surveillance — non diagnostique.</b> Les signes cliniques proviennent d'un <b>texte libre</b> : un signe « non mentionné » est <b>inconnu</b>, jamais « absent ». Les pourcentages sont donc des <b>bornes basses</b> (mentions / dossiers avec description clinique). Les effectifs sont affichés tels quels, y compris les petits ; interpréter avec prudence grâce à l'IC95 %. Aucun score ni modèle prédictif n'est calculé.
  <?php if (!$canIntimate): ?><br><i class="bi bi-lock"></i> Les signes de la sphère génitale / anale sont masqués pour votre rôle.<?php endif; ?></div>

<div class="sy-head"><div class="muted"><?= fr($m['n_total']) ?> dossiers dans la sélection · <?= fr($m['n_desc']) ?> avec description clinique exploitable</div>
  <div style="display:flex;gap:8px"><button type="button" class="dv-btn dv-btn-primary" id="syPdf"><i class="bi bi-file-earmark-pdf"></i> Exporter en PDF</button><span class="muted" id="syMsg" role="status"></span></div></div>

<div id="syReport">
<div class="sy-printhead"><h2>DVSSER — Symptômes &amp; profil clinique</h2>
  <p class="muted">Filtres : <?= h(implode(' · ', array_map(fn($k, $v) => "$k : $v", array_keys($flt), $flt))) ?> — généré le <?= h(date('d/m/Y H:i')) ?> par <?= h((string) Auth::user()) ?><br>
  Analyse descriptive de surveillance, non diagnostique. Fréquences = mentions dans le texte libre (borne basse).</p></div>
<div class="sy-tabs" role="tablist" id="syTabs"><?php $i = 0; foreach ($tabs as $k => $l): ?><button type="button" role="tab" data-t="<?= $k ?>" aria-selected="<?= $i++ === 0 ? 'true' : 'false' ?>"><?= h($l) ?></button><?php endforeach; ?></div>

<section class="sy-sec on" id="sy-overview"><h3 class="dv-section-title">1. Vue d'ensemble</h3>
  <?php $o = $res['overview']; ?>
  <div class="grid g4">
    <div class="dv-card sy-k1"><div class="muted">Dossiers dans la sélection</div><div class="sy-kpi"><?= fr($o['n_total']) ?></div><div class="muted">dont <?= fr($o['n_confirmed']) ?> confirmés</div></div>
    <div class="dv-card sy-k2"><div class="muted">Avec description clinique</div><div class="sy-kpi"><?= $o['desc_cell']['sup'] ? '—' : fr($o['desc_cell']['pct'], 1) . ' %' ?></div><div class="muted"><?= fr($o['n_desc']) ?> / <?= fr($o['n_total']) ?> (dénominateur des analyses)</div></div>
    <div class="dv-card sy-k3"><div class="muted">Éruption mentionnée</div><div class="sy-kpi" style="font-size:1.1rem"><?= sy_cell($o['eruption']) ?></div></div>
    <div class="dv-card sy-k4"><div class="muted">Fièvre mentionnée</div><div class="sy-kpi" style="font-size:1.1rem"><?= sy_cell($o['fievre']) ?></div></div>
  </div>
  <div class="dv-card" style="margin-top:16px"><div class="dv-card-header">Signes les plus fréquemment mentionnés</div>
    <table class="sy-tbl"><thead><tr><th>Signe</th><th>Fréquence (mentions / dossiers avec description)</th></tr></thead><tbody>
    <?php foreach ($o['top'] as $t): ?><tr><td><?= h($t['label']) ?></td><td><?= sy_cell($t['cell']) ?></td></tr><?php endforeach; ?>
    <?php if (!$o['top']): ?><tr><td colspan="2" class="muted">Aucune donnée.</td></tr><?php endif; ?></tbody></table></div>
</section>

<section class="sy-sec" id="sy-frequency"><div class="sy-head"><h3 class="dv-section-title">2. Fréquence des signes cliniques</h3><?= sy_export('frequency', $self) ?></div>
  <div class="dv-card"><div class="chart-box tall"><canvas id="cFreq"></canvas></div></div>
  <div class="dv-card" style="margin-top:16px;overflow:auto"><table class="sy-tbl"><thead><tr><th>Signe</th><th>Fréquence</th><th>Négation explicite</th><th>Hommes</th><th>Femmes</th></tr></thead><tbody>
  <?php foreach ($res['frequency'] as $r): ?><tr><td><?= h($r['label']) ?></td><td><?= sy_cell($r['cell']) ?></td><td class="num"><?= fr($r['explicit_absent']) ?></td><td><?= sy_cell($r['by_sex']['Hommes']) ?></td><td><?= sy_cell($r['by_sex']['Femmes']) ?></td></tr><?php endforeach; ?></tbody></table></div>
  <div class="dv-card" style="margin-top:16px;overflow:auto"><div class="dv-card-header">Par tranche d'âge (% des dossiers avec description de la tranche)</div><table class="sy-tbl"><thead><tr><th>Signe</th><?php foreach (MpoxDataset::AGE_GROUPS as $a): ?><th><?= h($a) ?></th><?php endforeach; ?></tr></thead><tbody>
  <?php foreach (array_slice($res['frequency'], 0, 10) as $r): ?><tr><td><?= h($r['label']) ?></td><?php foreach (MpoxDataset::AGE_GROUPS as $a): ?><td><?= sy_cell($r['by_age'][$a]) ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
</section>

<section class="sy-sec" id="sy-assoc"><div class="sy-head"><h3 class="dv-section-title">3. Associations de signes</h3><?= sy_export('assoc', $self) ?></div>
  <p class="muted">Co-occurrence descriptive (aucune causalité). Indice de Jaccard = (A et B) / (A ou B).</p>
  <div class="dv-card" style="overflow:auto"><table class="sy-tbl"><thead><tr><th>Signe A</th><th>Signe B</th><th>A et B (% des dossiers avec description)</th><th>Jaccard</th><th>B si A</th></tr></thead><tbody>
  <?php foreach ($res['assoc']['pairs'] as $p): ?><tr><td><?= h($p['a']) ?></td><td><?= h($p['b']) ?></td><td><?= sy_cell($p['cell']) ?></td><td class="num"><?= fr($p['jaccard'], 2) ?></td><td><?= sy_cell($p['b_given_a']) ?></td></tr><?php endforeach; ?>
  <?php if (!$res['assoc']['pairs']): ?><tr><td colspan="5" class="muted">Aucune paire avec au moins <?= SymptomAnalytics::MIN_CELL ?> dossiers.</td></tr><?php endif; ?></tbody></table></div>
  <div class="dv-card" style="margin-top:16px"><div class="dv-card-header">Profils cliniques les plus fréquents <span class="muted">(combinaisons parmi : <?= h(implode(', ', $res['assoc']['profile_basis'])) ?>)</span></div>
    <table class="sy-tbl"><tbody><?php foreach ($res['assoc']['profiles'] as $p): ?><tr><td><?= h(implode(' + ', $p['signs'])) ?></td><td><?= sy_cell($p['cell']) ?></td></tr><?php endforeach; ?>
    <?php if (!$res['assoc']['profiles']): ?><tr><td class="muted">Aucun profil avec au moins <?= SymptomAnalytics::MIN_CELL ?> dossiers.</td></tr><?php endif; ?></tbody></table></div>
</section>

<section class="sy-sec" id="sy-stats"><div class="sy-head"><h3 class="dv-section-title">Odds Ratio &amp; p-value : signes cliniques et issue</h3><?= sy_export('stats', $self) ?></div>
  <form method="get" class="filters" style="display:flex;gap:8px;align-items:end;margin-bottom:10px"><?php foreach ($f as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?><input type="hidden" name="map" value="<?= h($res['map']['symptom']) ?>">
    <div><label for="so">Issue étudiée</label><select class="dv-select" id="so" name="so" onchange="this.form.action='#stats';this.form.submit()"><?php foreach (AssociationService::OUTCOMES as $k => $o): ?><option value="<?= $k ?>" <?= $so === $k ? 'selected' : '' ?>><?= h($o[0]) ?></option><?php endforeach; ?></select></div></form>
  <div class="sy-warn dv-card" role="note"><b>Comment lire.</b> OR &gt; 1 : odds plus élevées d'« <?= h(AssociationService::OUTCOMES[$so][1]) ?> » quand le signe est mentionné ; OR &lt; 1 : plus faibles ; 1 = pas d'association. L'IC95 % indique la précision (s'il contient 1, l'association n'est pas statistiquement établie). La p-value ne mesure ni l'importance clinique ni la taille de l'effet ; le seuil de 0,05 est une convention. <b>Résultats bruts, non ajustés, non causaux</b> ; « non mentionné » signifie inconnu, pas absent. <?= count($stats['rows']) ?> comparaisons : des p &lt; 0,05 peuvent survenir par hasard (voir la colonne q, correction de Benjamini-Hochberg).
    <?php if (Auth::canPage('statistiques')): ?><a href="statistiques.php?<?= h(http_build_query($f + ['out' => $so])) ?>">Résultats statistiques détaillés (RR, ajustement, diagramme en forêt, calculateur)</a><?php endif; ?></div>
  <div class="dv-card" style="overflow:auto"><table class="sy-tbl"><thead><tr><th>Signe</th><th>Exposés : <?= h(AssociationService::OUTCOMES[$so][1]) ?> / n</th><th>Non exposés : <?= h(AssociationService::OUTCOMES[$so][1]) ?> / n</th><th>OR (IC95 %)</th><th>RR</th><th>p</th><th>q (BH)</th><th>Test</th></tr></thead><tbody>
  <?php foreach ($stats['rows'] as $t): $dir = !$t['significant'] ? 'ns' : ($t['or'] > 1 ? 'up' : 'down'); ?>
    <tr class="sy-or-<?= $dir ?>"><td><?= h(str_replace(' (mentionné vs non mentionné)', '', $t['label'])) ?><?= $t['low'] ? ' <span class="lvl lvl2" title="Peu d\'événements ou effectif théorique &lt; 5 : estimation fragile">fragile</span>' : '' ?></td>
      <td><?= fr($t['a']) ?> / <?= fr($t['n_exposed']) ?> <span class="muted">(<?= fr($t['risk_exposed'] * 100, 1) ?> %)</span></td>
      <td><?= fr($t['c']) ?> / <?= fr($t['n_unexposed']) ?> <span class="muted">(<?= fr($t['risk_unexposed'] * 100, 1) ?> %)</span></td>
      <td><b><?= StatsService::fmtNum($t['or']) ?></b><?= $t['corrected'] ? '*' : '' ?> <span class="muted">(<?= StatsService::fmtNum($t['or_lo']) ?> – <?= StatsService::fmtNum($t['or_hi']) ?>)</span></td>
      <td><?= StatsService::fmtNum($t['rr']) ?></td><td><b><?= StatsService::fmtP($t['p']) ?></b></td><td class="muted"><?= StatsService::fmtP($t['q']) ?></td><td class="muted"><?= h($t['test']) ?></td></tr>
  <?php endforeach; ?>
  <?php if (!$stats['rows']): ?><tr><td colspan="8" class="muted">Aucune comparaison possible dans la sélection (groupe vide ou aucun événement).</td></tr><?php endif; ?></tbody></table></div>
  <p class="muted" style="margin-top:8px">Population : dossiers avec description clinique et issue renseignée (<?= fr($stats['n_outcome']) ?> dossiers avec issue dans la sélection). Test : khi-deux de Pearson, ou test exact de Fisher si un effectif théorique est &lt; 5. * = une cellule nulle : correction de Haldane-Anscombe (+0,5). <?= fr($stats['skipped']) ?> signe(s) non comparables (aucun exposé, aucun non-exposé ou aucun événement). Lignes colorées : rouge = association significative positive, vert = négative, grisé = non significative.</p>
</section>

<section class="sy-sec" id="sy-chrono"><div class="sy-head"><h3 class="dv-section-title">4. Chronologie & délais</h3><?= sy_export('chrono', $self) ?></div>
  <p class="muted"><?= h($res['chrono']['rule']) ?></p>
  <div class="dv-card" style="overflow:auto"><table class="sy-tbl"><thead><tr><th>Délai (jours)</th><th>n valides</th><th>Manquants</th><th>Négatifs exclus</th><th>&gt; <?= SymptomAnalytics::MAX_DELAY ?> j exclus</th><th>Médiane [Q1–Q3]</th><th>Min–Max</th></tr></thead><tbody>
  <?php foreach (['onset_notif' => 'Début des signes → notification', 'onset_rash' => 'Début des signes → éruption', 'onset_sample' => 'Début des signes → prélèvement', 'notif_diag' => 'Notification → diagnostic'] as $k => $l): $d = $res['chrono'][$k]; ?>
    <tr><td><?= $l ?></td><td class="num"><?= fr($d['n_valid']) ?></td><td class="num"><?= fr($d['n_missing']) ?></td><td class="num"><?= fr($d['n_negative']) ?></td><td class="num"><?= fr($d['n_over']) ?></td>
      <td><?= $d['median'] === null ? '<span class="muted">—</span>' : '<b>' . fr($d['median'], 1) . '</b> [' . fr($d['p25'], 1) . '–' . fr($d['p75'], 1) . ']' ?></td><td><?= $d['min'] === null ? '—' : fr($d['min']) . '–' . fr($d['max']) ?></td></tr><?php endforeach; ?></tbody></table></div>
  <div class="grid g2" style="margin-top:16px"><div class="dv-card"><div class="dv-card-header">Distribution du délai début des signes → notification</div><div class="chart-box"><canvas id="cDelay"></canvas></div></div>
    <div class="dv-card"><div class="dv-card-header">Courbe épidémique par semaine de début des signes</div><div class="chart-box"><canvas id="cOnset"></canvas></div></div></div>
</section>

<section class="sy-sec" id="sy-lesions"><div class="sy-head"><h3 class="dv-section-title">5. Lésions cutanéo-muqueuses</h3><?= sy_export('lesions', $self) ?></div>
  <p class="muted"><?= h($res['lesions']['note']) ?></p>
  <div class="grid g2"><div class="dv-card"><div class="dv-card-header">Localisation citée</div><table class="sy-tbl"><tbody>
    <?php foreach ($res['lesions']['locations'] as $l): ?><tr><td><?= h($l['label']) ?><?= $l['intime'] ? ' <i class="bi bi-lock" title="Données restreintes"></i>' : '' ?></td><td><?= sy_cell($l['cell']) ?></td></tr><?php endforeach; ?>
    <tr><td><b>≥ 1 localisation précisée</b></td><td><?= sy_cell($res['lesions']['with_location']) ?></td></tr><tr><td><b>≥ 2 localisations</b></td><td><?= sy_cell($res['lesions']['multi_site']) ?></td></tr></tbody></table></div>
  <div class="dv-card"><div class="dv-card-header">Type de lésion cité</div><table class="sy-tbl"><tbody>
    <?php foreach ($res['lesions']['types'] as $l): ?><tr><td><?= h($l['label']) ?></td><td><?= sy_cell($l['cell']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
</section>

<section class="sy-sec" id="sy-severity"><div class="sy-head"><h3 class="dv-section-title">6. Gravité & complications</h3><?= sy_export('severity', $self) ?></div>
  <p class="muted"><?= h($res['severity']['note']) ?></p>
  <div class="grid g2"><div class="dv-card"><div class="dv-card-header">Indicateurs de gravité (tous dossiers)</div><table class="sy-tbl"><tbody>
    <?php foreach ($res['severity']['overall'] as $s): ?><tr><td><?= h($s['label']) ?></td><td><?= sy_cell($s['cell']) ?></td></tr><?php endforeach; ?></tbody></table></div>
  <div class="dv-card"><div class="dv-card-header">Complications mentionnées</div><table class="sy-tbl"><tbody>
    <?php foreach ($res['severity']['complications'] as $s): ?><tr><td><?= h($s['label']) ?></td><td><?= sy_cell($s['cell']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
  <div class="dv-card" style="margin-top:16px;overflow:auto"><div class="dv-card-header">Selon le statut VIH et la tranche d'âge</div><table class="sy-tbl"><thead><tr><th>Indicateur</th><th>Strate</th><th>Proportion</th></tr></thead><tbody>
    <?php foreach (array_merge($res['severity']['by_hiv'], $res['severity']['by_age']) as $s): ?><tr><td><?= h($s['indicator']) ?></td><td><?= h($s['stratum']) ?></td><td><?= sy_cell($s['cell']) ?></td></tr><?php endforeach; ?></tbody></table></div>
</section>

<section class="sy-sec" id="sy-map"><div class="sy-head"><h3 class="dv-section-title">7. Carte par district</h3><?= sy_export('map', $self) ?></div>
  <form method="get" class="filters" style="display:flex;gap:8px;align-items:end;margin-bottom:10px"><?php foreach ($f as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?>
    <div><label for="map">Signe cartographié</label><select class="dv-select" id="map" name="map" onchange="this.form.submit()"><?php foreach ($res['map_options'] as $o): ?><option value="<?= h($o['id']) ?>" <?= $res['map']['symptom'] === $o['id'] ? 'selected' : '' ?>><?= h($o['label']) ?></option><?php endforeach; ?></select></div></form>
  <p class="muted">Agrégats par district uniquement (jamais de point individuel). Valeurs réelles par district (gris = aucun dossier décrit). Les signes génitaux / anaux ne sont jamais cartographiés.</p>
  <div class="dv-card" style="padding:0;overflow:hidden"><div id="syMap"></div></div>
</section>

<section class="sy-sec" id="sy-quality"><div class="sy-head"><h3 class="dv-section-title">8. Qualité des données</h3><?= sy_export('quality', $self) ?></div>
  <p class="muted"><?= h($res['quality']['note']) ?></p>
  <div class="dv-card"><table class="sy-tbl"><thead><tr><th>Contrôle</th><th>Dossiers</th><th>%</th></tr></thead><tbody>
  <?php foreach ($res['quality']['items'] as $q): ?><tr><td><?= h($q['label']) ?></td><td class="num"><?= fr($q['k']) ?> / <?= fr($q['n']) ?></td><td class="num"><?= fr($q['pct'], 1) ?> %</td></tr><?php endforeach; ?></tbody></table></div>
  <p class="muted" style="margin-top:10px">Le dictionnaire de signes est modifiable dans <code>config/symptom_catalog.json</code> (mots-clés, négations). Les textes libres ne sont jamais affichés ni exportés.</p>
</section>
</div>

<link rel="stylesheet" href="vendor/leaflet/leaflet.css">
<script src="vendor/leaflet/leaflet.js"></script>
<script src="vendor/chart.umd.js"></script>
<script src="vendor/html2canvas.min.js"></script>
<script src="vendor/jspdf.umd.min.js"></script>
<?php $cartoKey = (string) env_get('CARTO_API_KEY', ''); $tileUrl = $cartoKey !== '' ? 'https://basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}.png?key=' . rawurlencode($cartoKey) : 'https://{s}.basemaps.cartocdn.com/rastertiles/voyager/{z}/{x}/{y}{r}.png'; ?>
<script>window.SYMP=<?= json_js($res) ?>;window.SYMP_TILES=<?= json_js($tileUrl) ?>;window.SYMP_LOG=<?= json_js('symptomes.php?' . http_build_query($self + ['export' => 'pdflog', 'section' => 'pdf'])) ?>;</script>
<script src="js/symptomes.js"></script>
<?php else: ?><div class="dv-alert dv-alert-error"><?= h($ctx['error'] ?? 'Données indisponibles.') ?></div><?php endif; ?>
<?php include __DIR__ . '/_footer.php'; ?>
