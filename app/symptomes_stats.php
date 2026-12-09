<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\AuthService;
use Pharmaco\Services\{ServiceFactory, MpoxDataset, SymptomAnalytics};
$auth = new AuthService();
$auth->requireLogin();

$ctx = ServiceFactory::context($_GET);
$canIntimate = $auth->can('Super Admin', 'Analyste');
$g = static fn(string $k): string => isset($_GET[$k]) && is_string($_GET[$k]) ? trim($_GET[$k]) : '';
$f = []; $ds = null;
if ($ctx->full) {
    $full = $ctx->full;
    foreach (['from', 'to'] as $k) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $g($k))) { $f[$k] = $g($k); } }
    if ($g('region') !== '' && in_array($g('region'), $ctx->regions, true)) { $f['region'] = $g('region'); }
    $inRegion = $full->filter(array_intersect_key($f, ['region' => 1]));
    $districts = $inRegion->distinct('district');
    if ($g('district') !== '' && in_array($g('district'), $districts, true)) { $f['district'] = $g('district'); }
    if (in_array($g('status'), ['confirmed', 'probable', 'suspect', 'negative'], true)) { $f['status'] = $g('status'); }
    if (in_array($g('age_group'), MpoxDataset::AGE_GROUPS, true)) { $f['age_group'] = $g('age_group'); }
    if (in_array($g('sex'), ['M', 'F'], true)) { $f['sex'] = $g('sex'); }
    $ds = $f ? $full->filter($f) : $full;
    $svc = new SymptomAnalytics($ds, $canIntimate);
    $res = $svc->build('eruption');
}

$page_title = 'Statistiques symptômes — OR / p-value'; $active_page = 'symptomes_stats';
include __DIR__ . '/_layout.php';

/** OR + IC95 % + verdict de significativité pour une paire de signes. */
function syo_sig(array $p): string {
    if (!is_numeric($p['or'])) { return 'Table dégénérée (un des groupes est vide) : OR indéfini.';
    }
    $lo = is_numeric($p['or_lo']) ? fr($p['or_lo'], 2) : '—';
    $hi = is_numeric($p['or_hi']) ? fr($p['or_hi'], 2) : '—';
    $pv = is_numeric($p['p_value']) ? fr($p['p_value'], 4) : '—';
    $sig = (is_numeric($p['p_value']) && $p['p_value'] < 0.05) ? 'Oui' : 'Non';
    return 'OR = ' . fr($p['or'], 2) . ' · IC95 % [' . $lo . ' – ' . $hi . '] · p = ' . $pv . ' → ' . ($sig === 'Oui' ? 'association statistiquement significative au seuil de 0,05.' : 'association non significative au seuil de 0,05.');
}

?>
<div class="dv-page-header"><h1><i class="bi bi-graph-up"></i> Statistiques des symptômes — Odds Ratio &amp; p-value</h1></div>
<div class="dv-alert dv-alert-info" role="note"><b>Analyse descriptive de surveillance — non diagnostique.</b>
  Les associations entre signes sont testées par <b>test exact de Fisher</b> sur des tableaux 2×2 (présence / absence de chaque signe dans les dossiers). Chaque association est décrite par son <b>Odds Ratio (OR)</b>, son <b>IC95 %</b> (échelle logarithmique, z = 1,96) et sa <b>p-value</b>.
  <br>Lecture prudente (cf. « Comprendre p-value, IC95, OR, RR et HR ») : si l’IC95 contient 1 → pas de conclusion statistique ; OR &gt; 1 = augmentation des odds chez les cas exposés ; OR &lt; 1 = diminution ; p &lt; 0,05 = résultat statistiquement significatif. Un OR ne doit pas être lu comme un risque relatif (RR).
</div>
<form class="dv-card filters" method="get" style="padding:14px;margin-bottom:16px">
  <div><label for="from">Du</label><input class="dv-input" type="date" id="from" name="from" value="<?= h($f['from'] ?? '') ?>"></div>
  <div><label for="to">Au</label><input class="dv-input" type="date" id="to" name="to" value="<?= h($f['to'] ?? '') ?>"></div>
  <div><label for="region">Région</label><select class="dv-select" id="region" name="region"><option value="">Toutes</option>
    <?php foreach ($ctx->regions as $r): ?><option <?= ($f['region'] ?? '') === $r ? 'selected' : '' ?>><?= h($r) ?></option><?php endforeach; ?></select></div>
  <div><label for="district">District</label><select class="dv-select" id="district" name="district"><option value="">Tous</option>
    <?php if (isset($districts)): foreach ($districts as $d): ?><option <?= ($f['district'] ?? '') === $d ? 'selected' : '' ?>><?= h($d) ?></option><?php endforeach; endif; ?></select></div>
  <div><label for="status">Statut du cas</label><select class="dv-select" id="status" name="status"><option value="">Tous</option>
    <?php foreach (['confirmed' => 'Confirmé', 'probable' => 'Probable', 'suspect' => 'Suspect', 'negative' => 'Négatif'] as $k => $l): ?><option value="<?= $k ?>" <?= ($f['status'] ?? '') === $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  <div><label for="age_group">Tranche d'âge</label><select class="dv-select" id="age_group" name="age_group"><option value="">Toutes</option>
    <?php foreach (MpoxDataset::AGE_GROUPS as $a): ?><option <?= ($f['age_group'] ?? '') === $a ? 'selected' : '' ?>><?= h($a) ?></option><?php endforeach; ?></select></div>
  <div><label for="sex">Sexe</label><select class="dv-select" id="sex" name="sex"><option value="">Tous</option><option value="M" <?= ($f['sex'] ?? '') === 'M' ? 'selected' : '' ?>>Hommes</option><option value="F" <?= ($f['sex'] ?? '') === 'F' ? 'selected' : '' ?>>Femmes</option></select></div>
  <button class="dv-btn dv-btn-primary">Filtrer</button><?php if ($f): ?><a class="dv-btn dv-btn-outline" href="symptomes_stats.php">Réinitialiser</a><?php endif; ?>
</form>

<?php if ($res): ?>
<div class="dv-card" style="margin-top:16px;overflow:auto"><div class="dv-card-header">Résultats des associations testées (OR / IC95 / p-value)</div>
<table class="sy-tbl"><thead><tr><th>Signe A</th><th>Signe B</th><th>Effectif (A et B / dossiers)</th><th>Odds Ratio</th><th>IC95 %</th><th>P-value</th><th>Interprétation</th></tr></thead><tbody>
<?php foreach ($res['assoc']['pairs'] as $p): ?><tr>
  <td><?= h($p['a']) ?></td><td><?= h($p['b']) ?></td>
  <td class="num"><?= fr($p['cell']['k']) ?>/<?= fr($p['cell']['n']) ?></td>
  <td class="num"><?= is_numeric($p['or']) ? fr($p['or'], 2) : '∞' ?></td>
  <td class="num"><?= (is_numeric($p['or_lo']) && is_numeric($p['or_hi'])) ? fr($p['or_lo'], 2) . ' – ' . fr($p['or_hi'], 2) : '—' ?></td>
  <td class="num"><?= is_numeric($p['p_value']) ? fr($p['p_value'], 4) : '—' ?></td>
  <td><?= syo_sig($p) ?></td>
</tr><?php endforeach; ?>
<?php if (!$res['assoc']['pairs']): ?><tr><td colspan="7" class="muted">Aucune paire avec au moins <?= SymptomAnalytics::MIN_CELL ?> dossiers.</td></tr><?php endif; ?></tbody></table>
</div>
<p class="muted">Dénominateur : dossiers avec description clinique exploitables (mêmes que pour les fréquences). Seules les paires issues du dictionnaire de signes (les signes intimes sont exclus pour les rôles non autorisés) sont incluses. Les résultats dépendent de la sélection (période, région, district, statut, âge, sexe).</p>
<?php else: ?><div class="dv-alert dv-alert-error">Données indisponibles.</div><?php endif; ?>
<?php include __DIR__ . '/_footer.php'; ?>
