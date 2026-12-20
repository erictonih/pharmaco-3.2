<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\Auth;
use Pharmaco\Services\{ServiceFactory, PrevisionsService, AssociationService};
Auth::requireLogin();

// La page ne calcule rien : elle affiche les filtres puis demande chaque bloc au service /ml/* (api/ml.php), en parallèle.
$ctx = ServiceFactory::context([]);
$P = PrevisionsService::params($_GET, $ctx, Auth::can('Super Admin', 'Analyste'));
$page_title = 'Prévisions & machine learning'; $active_page = 'previsions';
include __DIR__ . '/_layout.php';
?>
<style>
  .ml-tbl{width:100%;border-collapse:collapse;font-size:.84rem}.ml-tbl th,.ml-tbl td{padding:6px 8px;border-bottom:1px solid #e3e7ee;text-align:left;vertical-align:top}
  .ml-tbl thead th{background:#eef4fb;color:#1e3a5f;border-bottom:2px solid #bfd3ea}.ml-tbl tbody tr:nth-child(even){background:#f8fafc}
  .ml-k1{border-top:4px solid #0f6cbd}.ml-k2{border-top:4px solid #e3742f}.ml-k3{border-top:4px solid #16a34a}.ml-k4{border-top:4px solid #7c3aed}.ml-kpi{font-size:1.6rem;font-weight:700}
  .ml-up{color:#b91c1c;font-weight:600}.ml-down{color:#15803d;font-weight:600}.ml-best{background:#ecfdf5 !important;font-weight:600}
  .ml-type{display:inline-block;margin-left:8px;padding:1px 8px;border-radius:999px;background:#e0e7ff;color:#3730a3;font-size:.7rem;font-weight:600;vertical-align:middle;white-space:nowrap}
  #mlTree svg,#mlCoefD svg{width:100%;height:auto}
  .ml-warn{color:#92400e;font-size:.84rem;margin:4px 0}
  .ml-sc label{display:flex;gap:6px;align-items:center;font-size:.84rem;margin:3px 0}
  .ml-load{display:flex;align-items:center;gap:10px;padding:26px;color:#64748b;font-size:.9rem}
  .ml-spin{width:18px;height:18px;border:3px solid #cbd5e1;border-top-color:#0f6cbd;border-radius:50%;animation:mlspin .8s linear infinite}
  @keyframes mlspin{to{transform:rotate(360deg)}}
  .ml-part{min-height:60px}
  .ml-period{display:flex;flex-wrap:wrap;align-items:center;gap:10px 14px;padding:10px 14px;margin-bottom:10px;position:sticky;top:0;z-index:5}
  .ml-period .lab{font-size:.78rem;color:#64748b;font-weight:600}
  .ml-presets{display:flex;flex-wrap:wrap;gap:6px}.ml-presets button{border:1px solid #cbd5e1;background:#fff;border-radius:999px;padding:4px 12px;font-size:.8rem;cursor:pointer;color:#1e293b}
  .ml-presets button.on{background:#0f6cbd;border-color:#0f6cbd;color:#fff}
  .ml-period input[type=date]{padding:4px 8px;width:150px;max-width:100%;flex:0 0 auto}.ml-info{margin-left:auto;font-size:.8rem;color:#475569}
  @media (prefers-reduced-motion:reduce){.ml-spin{animation:none}}
</style>
<?php if (!$P): ?><div class="dv-alert dv-alert-error"><?= h($ctx['error'] ?? 'Données indisponibles.') ?></div><?php else: $f = $P['f']; ?>
<div class="dv-card ml-period" id="mlPeriod" data-min="<?= h($P['dmin']) ?>" data-max="<?= h($P['dmax']) ?>" role="group" aria-label="Période d'analyse">
  <span class="lab">Période</span>
  <div class="ml-presets"><?php foreach ([28 => '4 sem.', 56 => '8 sem.', 91 => '3 mois', 182 => '6 mois', 365 => '1 an', 0 => 'Tout'] as $d => $l): ?><button type="button" data-days="<?= $d ?>"><?= $l ?></button><?php endforeach; ?></div>
  <label class="lab" for="from">Du</label><input class="dv-input" type="date" id="from" name="from" form="mlForm" value="<?= h($f['from'] ?? '') ?>">
  <label class="lab" for="to">Au</label><input class="dv-input" type="date" id="to" name="to" form="mlForm" value="<?= h($f['to'] ?? '') ?>">
  <span class="ml-info" id="mlPeriodInfo" role="status"></span>
</div>
<form class="dv-card filters" id="mlForm" method="get" style="padding:14px">
  <div><label for="region">Région</label><select class="dv-select" id="region" name="region"><option value="">Toutes</option><?php foreach ($ctx['regions'] as $r): ?><option <?= ($f['region'] ?? '') === $r ? 'selected' : '' ?>><?= h($r) ?></option><?php endforeach; ?></select></div>
  <div><label for="district">District</label><select class="dv-select" id="district" name="district"><option value="">Tous</option><?php foreach ($P['districts'] as $d): ?><option <?= ($f['district'] ?? '') === $d ? 'selected' : '' ?>><?= h($d) ?></option><?php endforeach; ?></select></div>
  <div><label for="base">Cas comptés</label><select class="dv-select" id="base" name="base"><option value="all" <?= $P['base'] === 'all' ? 'selected' : '' ?>>Tous</option><option value="confirmed" <?= $P['base'] === 'confirmed' ? 'selected' : '' ?>>Confirmés</option></select></div>
  <div><label for="h">Horizon (sem.)</label><select class="dv-select" id="h" name="h"><?php foreach ([2, 4, 6, 8] as $k): ?><option <?= $P['hz'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></div>
  <div><label for="trim">Sem. récentes écartées</label><select class="dv-select" id="trim" name="trim"><?php foreach ([0, 1, 2] as $k): ?><option <?= $P['trim'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></div>
  <div><label for="reg_n">Fenêtre de régression</label><select class="dv-select" id="reg_n" name="reg_n"><?php foreach (['12' => '12 sem.', '26' => '26 sem.', '0' => 'Toutes'] as $k => $l): ?><option value="<?= $k ?>" <?= (string) $P['regN'] === (string) $k ? 'selected' : '' ?>><?= $l ?></option><?php endforeach; ?></select></div>
  <div><label for="dl">Délai</label><select class="dv-select" id="dl" name="dl"><option value="raw">Jours</option><option value="log" <?= $P['dlog'] ? 'selected' : '' ?>>ln(1 + jours)</option></select></div>
  <div><label for="trees">Arbres</label><select class="dv-select" id="trees" name="trees"><?php foreach ([50, 100, 200] as $k): ?><option <?= $P['trees'] === $k ? 'selected' : '' ?>><?= $k ?></option><?php endforeach; ?></select></div>
  <?php if ($_GET): ?><a class="dv-btn dv-btn-outline" href="previsions.php">Réinitialiser</a><?php endif; ?>
</form>
<p class="ml-warn" style="margin:8px 2px">Analyse exploratoire — ne constitue ni une prévision officielle ni un outil diagnostique.</p>

<h3 class="dv-section-title">1. Prévision hebdomadaire</h3>
<div class="ml-part" data-part="forecast"><div class="ml-load" role="status"><span class="ml-spin"></span> Calcul en cours…</div></div>
<h3 class="dv-section-title">2. Districts en hausse</h3>
<div class="ml-part" data-part="hotspots"><div class="ml-load" role="status"><span class="ml-spin"></span> Calcul en cours…</div></div>
<h3 class="dv-section-title">3. Régression linéaire</h3>
<div class="ml-part" data-part="regression"><div class="ml-load" role="status"><span class="ml-spin"></span> Calcul en cours…</div></div>
<h3 class="dv-section-title">4. Régression logistique et forêt aléatoire</h3>
<div class="ml-part" data-part="models">
  <div class="dv-card filters" style="padding:14px;margin-bottom:12px">
    <div><label for="mlOut">Issue à estimer</label><select class="dv-select" id="mlOut"><?php foreach (AssociationService::OUTCOMES as $k => $o): ?><option value="<?= $k ?>" <?= $P['out'] === $k ? 'selected' : '' ?>><?= h($o[0]) ?></option><?php endforeach; ?></select></div>
    <button class="dv-btn dv-btn-primary" id="mlRun" type="button"><i class="bi bi-cpu"></i> Lancer l'analyse</button>
  </div>
  <div id="mlModelsOut"></div>
</div>
<script src="vendor/chart.umd.js"></script>
<script src="js/previsions.js"></script>
<?php endif; ?>
<?php include __DIR__ . '/_footer.php'; ?>
