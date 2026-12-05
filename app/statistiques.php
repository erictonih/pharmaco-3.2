<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\Auth;
use Pharmaco\Services\{ServiceFactory, MpoxDataset, SymptomAnalytics, AssociationService, StatsService};
Auth::requireLogin();

$ctx = ServiceFactory::context([]);
$canIntimate = Auth::can('Super Admin', 'Analyste');
$g = static fn(string $k): string => isset($_GET[$k]) && is_string($_GET[$k]) ? trim($_GET[$k]) : '';
$f = []; $res = null; $districts = []; $flt = [];
if ($ctx['full']) {
    $full = $ctx['full'];
    foreach (['from', 'to'] as $k) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $g($k))) { $f[$k] = $g($k); } }
    if ($g('region') !== '' && in_array($g('region'), $ctx['regions'], true)) { $f['region'] = $g('region'); }
    $districts = $full->filter(array_intersect_key($f, ['region' => 1]))->distinct('district');
    if ($g('district') !== '' && in_array($g('district'), $districts, true)) { $f['district'] = $g('district'); }
    if (in_array($g('status'), ['confirmed', 'probable', 'suspect', 'negative'], true)) { $f['status'] = $g('status'); }
    if (in_array($g('age_group'), MpoxDataset::AGE_GROUPS, true)) { $f['age_group'] = $g('age_group'); }
    if (in_array($g('sex'), ['M', 'F'], true)) { $f['sex'] = $g('sex'); }
    $ds = $f ? $full->filter($f) : $full;
    $svc = new SymptomAnalytics($ds, $canIntimate);
    $out = isset(AssociationService::OUTCOMES[$g('out')]) ? $g('out') : 'hosp';
    $adj = isset(AssociationService::ADJUST[$g('adj')]) ? $g('adj') : 'none';
    $fam = isset(AssociationService::FAMILIES[$g('fam')]) ? $g('fam') : 'both';
    $res = AssociationService::compute($svc->statRows(), $svc->statSymptoms(), $out, $adj, $fam);
    $statusLab = ['confirmed' => 'Confirmé', 'probable' => 'Probable', 'suspect' => 'Suspect', 'negative' => 'Négatif'];
    $flt = array_filter([
        'Période (date de notification)' => ($f['from'] ?? '…') . ' → ' . ($f['to'] ?? '…'), 'Région' => $f['region'] ?? null, 'District' => $f['district'] ?? null,
        'Statut' => isset($f['status']) ? $statusLab[$f['status']] : null, 'Tranche d\'âge' => $f['age_group'] ?? null, 'Sexe' => isset($f['sex']) ? ($f['sex'] === 'M' ? 'Hommes' : 'Femmes') : null,
    ], fn($v) => $v !== null);
    if ($g('export') === 'csv') {
        error_log('[pharmaco][export] ' . json_encode(['module' => 'statistiques', 'format' => 'csv', 'user' => Auth::user(), 'role' => Auth::role(), 'filters' => $f, 'at' => date('c')], JSON_UNESCAPED_UNICODE));
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="statistiques_' . $out . '_' . date('Ymd') . '.csv"'); header('X-Content-Type-Options: nosniff');
        echo AssociationService::csv($res, $flt, (string) Auth::user()); exit;
    }
}
// Calculateur 2×2 manuel (entiers bornés)
$calc = null; $cin = [];
foreach (['a', 'b', 'c', 'd'] as $k) { $cin[$k] = isset($_GET['t' . $k]) && preg_match('/^\d{1,7}$/', (string) $_GET['t' . $k]) ? (int) $_GET['t' . $k] : null; }
if (!in_array(null, $cin, true)) { $calc = StatsService::table($cin['a'], $cin['b'], $cin['c'], $cin['d']); $calcText = StatsService::reading('Exposition', 'événement', $calc); }

$page_title = 'Résultats statistiques'; $active_page = 'statistiques';
include __DIR__ . '/_layout.php';
?>
<style>
  .st-note{border-left:4px solid #4338ca;background:#eef2ff;padding:10px 14px;font-size:.84rem;margin-bottom:14px}
  .st-tbl{width:100%;border-collapse:collapse;font-size:.84rem}.st-tbl th,.st-tbl td{padding:6px 8px;border-bottom:1px solid #e3e7ee;text-align:left;vertical-align:top}
  .st-tbl thead th{background:#eef4fb;color:#1e3a5f;border-bottom:2px solid #bfd3ea;position:sticky;top:0}.st-tbl tbody tr:nth-child(even){background:#f8fafc}
  .st-up td:first-child{border-left:4px solid #dc2626}.st-down td:first-child{border-left:4px solid #16a34a}.st-ns{color:#64748b}
  .st-k1,.st-k2,.st-k3,.st-k4{border-top:4px solid #4338ca}.st-k2{border-top-color:#16a34a}.st-k3{border-top-color:#e3742f}.st-k4{border-top-color:#0f6cbd}
  .st-kpi{font-size:1.6rem;font-weight:700}.st-read li{margin:6px 0;font-size:.86rem}
  .st-learn details{border:1px solid #e3e7ee;border-radius:8px;margin:8px 0;padding:8px 12px;background:#fff}.st-learn summary{cursor:pointer;font-weight:600}
  .st-learn p,.st-learn li{font-size:.86rem;line-height:1.5}
  #stForest svg{width:100%;height:auto}.st-eq{font-family:ui-monospace,monospace;background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:.82rem}
  .st-calc input{width:90px}
</style>
<?php if (!$res): ?><div class="dv-alert dv-alert-error"><?= h($ctx['error'] ?? 'Données indisponibles.') ?></div><?php else: ?>
<form class="dv-card filters" method="get" style="padding:14px">
  <div><label for="from">Du</label><input class="dv-input" type="date" id="from" name="from" value="<?= h($f['from'] ?? '') ?>"></div>
  <div><label for="to">Au</label><input class="dv-input" type="date" id="to" name="to" value="<?= h($f['to'] ?? '') ?>"></div>
  <div><label for="region">Région</label><select class="dv-select" id="region" name="region"><option value="">Toutes</option><?php foreach ($ctx['regions'] as $r): ?><option <?= ($f['region'] ?? '') === $r ? 'selected' : '' ?>><?= h($r) ?></option><?php endforeach; ?></select></div>
  <div><label for="district">District</label><select class="dv-select" id="district" name="district"><option value="">Tous</option><?php foreach ($districts as $d): ?><option <?= ($f['district'] ?? '') === $d ? 'selected' : '' ?>><?= h($d) ?></option><?php endforeach; ?></select></div>
  <div><label for="status">Statut du cas</label><select class="dv-select" id="status" name="status"><option value="">Tous</option><?php foreach (['confirmed' => 'Confirmé', 'probable' => 'Probable', 'suspect' => 'Suspect', 'negative' => 'Négatif'] as $k => $l): ?><option value="<?= $k ?>" <?= ($f['status'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  <div><label for="age_group">Tranche d'âge</label><select class="dv-select" id="age_group" name="age_group"><option value="">Toutes</option><?php foreach (MpoxDataset::AGE_GROUPS as $a): ?><option <?= ($f['age_group'] ?? '') === $a ? 'selected' : '' ?>><?= h($a) ?></option><?php endforeach; ?></select></div>
  <div><label for="sex">Sexe</label><select class="dv-select" id="sex" name="sex"><option value="">Tous</option><option value="M" <?= ($f['sex'] ?? '') === 'M' ? 'selected' : '' ?>>Hommes</option><option value="F" <?= ($f['sex'] ?? '') === 'F' ? 'selected' : '' ?>>Femmes</option></select></div>
  <div><label for="out">Issue étudiée</label><select class="dv-select" id="out" name="out"><?php foreach (AssociationService::OUTCOMES as $k => $o): ?><option value="<?= $k ?>" <?= $out === $k ? 'selected' : '' ?>><?= h($o[0]) ?></option><?php endforeach; ?></select></div>
  <div><label for="fam">Expositions</label><select class="dv-select" id="fam" name="fam"><?php foreach (AssociationService::FAMILIES as $k => $l): ?><option value="<?= $k ?>" <?= $fam === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <div><label for="adj">Ajustement</label><select class="dv-select" id="adj" name="adj"><?php foreach (AssociationService::ADJUST as $k => $l): ?><option value="<?= $k ?>" <?= $adj === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
  <button class="dv-btn dv-btn-primary">Calculer</button><?php if ($f || $_GET): ?><a class="dv-btn dv-btn-outline" href="statistiques.php">Réinitialiser</a><?php endif; ?>
  <a class="dv-btn dv-btn-outline" href="statistiques.php?<?= h(http_build_query($f + ['out' => $out, 'fam' => $fam, 'adj' => $adj, 'export' => 'csv'])) ?>"><i class="bi bi-filetype-csv"></i> CSV</a>
</form>

<div class="st-note" role="note"><b>Associations exploratoires, non causales.</b> Les résultats sont <b><?= $adj === 'none' ? 'bruts (non ajustés)' : 'ajustés par Mantel-Haenszel sur ' . ($adj === 'sex' ? 'le sexe' : 'la tranche d\'âge') ?></b>. Les signes cliniques viennent d'un texte libre : « non mentionné » signifie inconnu, pas absent. Le hazard ratio (HR) n'est pas calculé : le Sheet ne contient pas de durée de suivi.</div>

<h3 class="dv-section-title">1. Synthèse</h3>
<div class="grid g4" style="margin-bottom:16px">
  <div class="dv-card st-k1"><div class="muted">Issue étudiée</div><div class="st-kpi" style="font-size:1.05rem"><?= h($res['outcome_label']) ?></div><div class="muted"><?= fr($res['n_outcome']) ?> dossiers avec issue exploitable</div></div>
  <div class="dv-card st-k4"><div class="muted">Comparaisons réalisées</div><div class="st-kpi"><?= fr($res['n_tests']) ?></div><div class="muted"><?= fr($res['skipped']) ?> non comparables (groupe vide / aucun événement)</div></div>
  <div class="dv-card st-k3"><div class="muted">p &lt; 0,05</div><div class="st-kpi"><?= fr($res['n_sig']) ?></div><div class="muted">sans correction des comparaisons multiples</div></div>
  <div class="dv-card st-k2"><div class="muted">q &lt; 0,05 (Benjamini-Hochberg)</div><div class="st-kpi"><?= fr($res['n_sig_fdr']) ?></div><div class="muted">après correction du taux de fausses découvertes</div></div>
</div>

<h3 class="dv-section-title">2. Diagramme en forêt (OR et IC95 %, échelle logarithmique)</h3>
<div class="dv-card" style="margin-bottom:16px"><div id="stForest"></div>
  <p class="muted">Carré rouge : association positive significative (p &lt; 0,05) ; vert : négative significative ; gris : non significative. La ligne verticale (OR = 1) marque l'absence d'association : un IC95 % qui la traverse n'écarte pas l'absence d'effet. Les 25 comparaisons les plus significatives sont tracées.</p></div>

<h3 class="dv-section-title">3. Résultats détaillés</h3>
<div class="dv-card" style="margin-bottom:16px;overflow:auto;max-height:640px"><table class="st-tbl"><thead><tr><th>Exposition</th><th>Exposés<br><span class="muted">événements / n</span></th><th>Non exposés<br><span class="muted">événements / n</span></th><th>Risque exp. vs non exp.</th><th>RR (IC95 %)</th><th>OR (IC95 %)</th><th>p</th><th>q (BH)</th><?php if ($adj !== 'none'): ?><th>OR ajusté (IC95 %) ; p</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($res['rows'] as $t): $dir = !$t['significant'] ? 'ns' : ($t['or'] > 1 ? 'up' : 'down'); ?>
  <tr class="st-<?= $dir ?>"><td><?= h(str_replace(' (mentionné vs non mentionné)', '', $t['label'])) ?><div class="muted"><?= h($t['group']) ?><?= $t['low'] ? ' · <b style="color:#b45309">estimation fragile (peu d\'événements)</b>' : '' ?></div></td>
    <td><?= fr($t['a']) ?> / <?= fr($t['n_exposed']) ?></td><td><?= fr($t['c']) ?> / <?= fr($t['n_unexposed']) ?></td>
    <td><?= fr($t['risk_exposed'] * 100, 1) ?> % vs <?= fr($t['risk_unexposed'] * 100, 1) ?> %<div class="muted">Δ = <?= fr($t['rd'] * 100, 1) ?> pts (<?= fr($t['rd_lo'] * 100, 1) ?> à <?= fr($t['rd_hi'] * 100, 1) ?>)</div></td>
    <td><?= StatsService::fmtNum($t['rr']) ?> <span class="muted">(<?= StatsService::fmtNum($t['rr_lo']) ?> – <?= StatsService::fmtNum($t['rr_hi']) ?>)</span></td>
    <td><b><?= StatsService::fmtNum($t['or']) ?></b><?= $t['corrected'] ? '*' : '' ?> <span class="muted">(<?= StatsService::fmtNum($t['or_lo']) ?> – <?= StatsService::fmtNum($t['or_hi']) ?>)</span></td>
    <td><b><?= StatsService::fmtP($t['p']) ?></b><div class="muted"><?= h($t['test']) ?></div></td><td class="muted"><?= StatsService::fmtP($t['q']) ?></td>
    <?php if ($adj !== 'none'): ?><td><?php if ($t['adj']): ?><b><?= StatsService::fmtNum($t['adj']['or']) ?></b> <span class="muted">(<?= StatsService::fmtNum($t['adj']['lo']) ?> – <?= StatsService::fmtNum($t['adj']['hi']) ?>) ; p <?= StatsService::fmtP($t['adj']['p']) ?></span><?php else: ?><span class="muted"><?= h($t['adj_note'] ?? '—') ?></span><?php endif; ?></td><?php endif; ?></tr>
<?php endforeach; ?>
<?php if (!$res['rows']): ?><tr><td colspan="9" class="muted">Aucune comparaison possible dans la sélection.</td></tr><?php endif; ?></tbody></table></div>
<p class="muted" style="margin:-6px 0 16px">RR = risque exposés ÷ risque non exposés ; OR = (a/b) ÷ (c/d) ; IC95 % de Woolf (OR) et de Katz (RR) ; Δ = différence de risque (IC de Wald). p : khi-deux de Pearson, ou test exact de Fisher si un effectif théorique &lt; 5. * : une cellule est nulle, correction de Haldane-Anscombe (+0,5). Seuil α = 0,05 (convention).</p>

<h3 class="dv-section-title">4. Lecture automatique des principaux résultats</h3>
<div class="dv-card" style="margin-bottom:16px"><?php $top = array_slice(array_filter($res['rows'], fn($t) => $t['significant']), 0, 8); ?>
  <?php if ($top): ?><ul class="st-read"><?php foreach ($top as $t): ?><li><?= h($t['reading']) ?></li><?php endforeach; ?></ul>
  <?php else: ?><p class="muted" style="margin:0">Aucune association statistiquement significative au seuil de 5 % dans la sélection. Cela ne prouve pas l'absence d'effet : la puissance peut être insuffisante (voir la largeur des IC95 %).</p><?php endif; ?>
  <p class="muted" style="margin-bottom:0">Formulation prudente : « différence statistiquement significative au seuil de 5 % », jamais « prouvé ». Importance clinique, biais de confusion, puissance et comparaisons multiples restent à discuter.</p></div>

<h3 class="dv-section-title">5. Calculateur d'un tableau 2×2</h3>
<div class="dv-card st-calc" style="margin-bottom:16px;padding:14px">
  <form method="get"><?php foreach ($f + ['out' => $out, 'fam' => $fam, 'adj' => $adj] as $k => $v): ?><input type="hidden" name="<?= h($k) ?>" value="<?= h($v) ?>"><?php endforeach; ?>
    <table class="st-tbl" style="max-width:520px"><thead><tr><th></th><th>Événement</th><th>Pas d'événement</th></tr></thead><tbody>
      <tr><td><b>Exposés</b></td><td><input class="dv-input" type="number" min="0" max="9999999" name="ta" value="<?= h($cin['a'] ?? '') ?>" aria-label="a : exposés avec événement" required></td><td><input class="dv-input" type="number" min="0" max="9999999" name="tb" value="<?= h($cin['b'] ?? '') ?>" aria-label="b : exposés sans événement" required></td></tr>
      <tr><td><b>Non exposés</b></td><td><input class="dv-input" type="number" min="0" max="9999999" name="tc" value="<?= h($cin['c'] ?? '') ?>" aria-label="c : non exposés avec événement" required></td><td><input class="dv-input" type="number" min="0" max="9999999" name="td" value="<?= h($cin['d'] ?? '') ?>" aria-label="d : non exposés sans événement" required></td></tr></tbody></table>
    <button class="dv-btn dv-btn-primary" style="margin-top:8px">Calculer</button></form>
  <?php if ($calc): ?><div style="margin-top:12px"><?php if ($calc['evaluable']): ?>
    <p><b>Risque exposés</b> <?= fr($calc['risk_exposed'] * 100, 1) ?> % · <b>non exposés</b> <?= fr($calc['risk_unexposed'] * 100, 1) ?> % · <b>RR</b> <?= StatsService::fmtNum($calc['rr']) ?> (<?= StatsService::fmtNum($calc['rr_lo']) ?> – <?= StatsService::fmtNum($calc['rr_hi']) ?>) · <b>OR</b> <?= StatsService::fmtNum($calc['or']) ?> (<?= StatsService::fmtNum($calc['or_lo']) ?> – <?= StatsService::fmtNum($calc['or_hi']) ?>) · <b>p</b> <?= StatsService::fmtP($calc['p']) ?> (<?= h($calc['test']) ?>)</p>
    <p class="muted"><?= h($calcText) ?></p>
    <?php else: ?><p class="muted"><?= h($calcText) ?></p><?php endif; ?></div><?php endif; ?></div>

<h3 class="dv-section-title">6. Comment lire ces résultats</h3>
<div class="dv-card st-learn" style="margin-bottom:16px;padding:14px">
  <p class="muted" style="margin-top:0">Synthèse des principes de lecture d'un guide pour thèses de médecine (<a href="https://these-medecine.fr/comprendre-p-value-ic95-or-rr-hr-these-medecine/" target="_blank" rel="noopener noreferrer">these-medecine.fr</a>), reformulée et appliquée aux calculs ci-dessus.</p>
  <details open><summary>La p-value : ce qu'elle dit… et ne dit pas</summary><p>Elle répond à : « si l'hypothèse nulle était vraie (pas d'association), des données aussi éloignées seraient-elles surprenantes ? » Elle ne mesure ni l'importance clinique, ni la taille de l'effet, ni la qualité de l'étude, ni la probabilité que l'hypothèse nulle soit vraie. Le seuil de 0,05 est une <b>convention</b>, pas une frontière magique : une différence minime peut avoir p &lt; 0,001 sur un grand effectif, et une différence importante p = 0,08 sur un petit effectif.</p></details>
  <details><summary>L'IC95 % : la précision de l'estimation</summary><p>C'est la plage de valeurs compatibles avec les données, dans le cadre du modèle. Valeur d'absence d'effet : <b>1</b> pour un OR ou un RR, <b>0</b> pour une différence. Un IC étroit (ex. 1,8 – 2,2) indique une estimation précise ; un IC large (ex. 0,8 – 5,1) indique une estimation imprécise, souvent faute d'effectifs. Présentez toujours l'IC95 % avec la p-value.</p></details>
  <details><summary>OR (odds ratio) : formule et lecture</summary><p>Odds = événements ÷ non-événements (20 sur 100 : risque 0,20, odds 20/80 = 0,25). <span class="st-eq">OR = (a/b) ÷ (c/d)</span>. OR &gt; 1 : odds plus élevées chez les exposés ; OR &lt; 1 : plus faibles ; OR = 1 : pas d'association. L'OR peut paraître un effet « trop fort » : un risque qui passe de 50 % à 75 % donne un RR de 1,5 mais un OR de 3. L'OR est l'indicateur naturel de la régression logistique et des études cas-témoins ; quand l'événement est fréquent, il surestime le RR.</p></details>
  <details><summary>RR (risque relatif)</summary><p><span class="st-eq">RR = risque des exposés ÷ risque des non exposés</span> (30 % contre 15 % : RR = 2,0). Plus intuitif que l'OR, mais à compléter par le risque absolu : un RR de 2,0 peut correspondre à 1 % contre 2 % ou à 20 % contre 40 %. C'est pourquoi les risques et leur différence sont affichés.</p></details>
  <details><summary>HR (hazard ratio)</summary><p>Il sert aux analyses de délai jusqu'à un événement (survie, récidive…) et compare des vitesses instantanées de survenue. Il n'est <b>pas calculé ici</b> : le Sheet ne contient pas de durée de suivi par patient.</p></details>
  <details><summary>Sens de l'effet, brut ou ajusté</summary><p>Le sens dépend du codage de l'événement et du groupe de référence : un OR &gt; 1 pour « hospitalisation » signifie plus d'hospitalisations chez les exposés. Un résultat <b>brut</b> peut changer une fois les facteurs de confusion pris en compte (exemple : OR brut 2,10 → ajusté 1,25, IC contenant 1). L'option « Ajustement » applique un OR de Mantel-Haenszel sur le sexe ou la tranche d'âge ; un vrai ajustement multivarié (régression logistique) n'est pas fourni.</p></details>
  <details><summary>Erreurs fréquentes</summary><ul><li>Confondre significativité statistique et importance clinique.</li><li>Conclure qu'un résultat non significatif prouve l'absence d'effet.</li><li>Interpréter un OR comme un RR.</li><li>Oublier le codage de l'événement et le groupe de référence.</li><li>Comparer seulement les p-values, ignorer les IC95 % larges.</li><li>Multiplier les tests : avec 20 comparaisons à 5 %, une association « significative » est attendue par hasard (d'où la colonne q).</li></ul></details>
  <details><summary>Checklist avant de rédiger</summary><ul><li>Estimation principale identifiée et nommée (OR, RR…), groupe de référence et événement explicites.</li><li>Résultats bruts distingués des ajustés ; IC95 % présentés avec la p-value.</li><li>Importance clinique discutée séparément de la significativité.</li><li>Limites évoquées : puissance, biais, confusion, comparaisons multiples, texte libre (« non mentionné » ≠ absent), issues sans distinction « non » / « non renseigné ».</li></ul></details>
</div>

<script>window.STAT_ROWS=<?= json_js(array_map(fn($t) => ['label' => str_replace(' (mentionné vs non mentionné)', '', $t['label']), 'or' => $t['or'], 'lo' => $t['or_lo'], 'hi' => $t['or_hi'], 'p' => $t['p'], 'sig' => $t['significant'], 'a' => $t['a'], 'n1' => $t['n_exposed'], 'c' => $t['c'], 'n0' => $t['n_unexposed']], array_slice($res['rows'], 0, 25))) ?>;</script>
<script src="js/statistiques.js"></script>
<?php endif; ?>
<?php include __DIR__ . '/_footer.php'; ?>
