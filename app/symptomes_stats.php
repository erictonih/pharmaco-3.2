<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\AuthService;
use Pharmaco\Services\{ServiceFactory, SymptomAnalytics};
$auth = new AuthService();
$auth->requireLogin();

$ctx = ServiceFactory::context([]);
$canIntimate = $auth->can('Super Admin', 'Analyste');
$res = null;
if ($ctx->full) { $svc = new SymptomAnalytics($ctx->full, $canIntimate); $res = $svc->build('eruption'); }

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
