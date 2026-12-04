<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\Auth;
use Pharmaco\Users\{UserService, BackupService};
use Pharmaco\Auth\Pages;
Auth::requireRole('Super Admin');                     // page réservée au Super Admin

$me = (string) Auth::user();
$error = null; $form = ['username' => '', 'role' => 'Visualiseur', 'type' => 'permanent', 'expires' => '', 'pages' => Pages::defaults()]; $diag = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::csrfCheck();
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'create') {
        $form = ['username' => trim((string) ($_POST['username'] ?? '')), 'role' => (string) ($_POST['role'] ?? ''), 'type' => (string) ($_POST['type'] ?? 'permanent'), 'expires' => (string) ($_POST['expires'] ?? ''), 'pages' => Pages::fromInput($_POST['pages'] ?? [])];
        $error = UserService::create($me, $form['username'], $form['role'], (string) ($_POST['password'] ?? ''), (string) ($_POST['confirm'] ?? ''), $form['type'], $form['expires'], $form['pages']);
        if ($error === null) { header('Location: utilisateurs.php?ok=created'); exit(); }
    } elseif ($action === 'pages') {
        $error = UserService::setPages($me, trim((string) ($_POST['username'] ?? '')), Pages::fromInput($_POST['pages'] ?? []));
        if ($error === null) { header('Location: utilisateurs.php?ok=pages'); exit(); }
    } elseif ($action === 'delete') {
        $error = UserService::delete($me, trim((string) ($_POST['username'] ?? '')));
        if ($error === null) { header('Location: utilisateurs.php?ok=deleted'); exit(); }
    } elseif ($action === 'export' || $action === 'snapshot_dl') {
        $st = UserService::store(); $json = null;
        try {
            if ($st && $action === 'export') { $json = (string) json_encode(BackupService::export($st), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT); }
            elseif ($st) { $json = $st->snapshot((string) ($_POST['id'] ?? '')); if ($json === null) { $error = 'Sauvegarde introuvable.'; } }
            else { $error = 'Aucun stockage configuré.'; }
        } catch (\Throwable $e) { error_log('[pharmaco][backup] export : ' . $e->getMessage()); $error = 'Export impossible : base injoignable.'; }
        if ($json !== null) {
            error_log("[pharmaco][backup] $me a téléchargé une sauvegarde");
            header('Content-Type: application/json; charset=utf-8'); header('Cache-Control: no-store');
            header('Content-Disposition: attachment; filename="pharmaco-sauvegarde-' . gmdate('Ymd-His') . '.json"'); echo $json; exit();
        }
    } elseif ($action === 'import') {
        $f = $_FILES['backup'] ?? null; $st = UserService::store();
        if (!$st) { $error = 'Aucun stockage configuré.'; }
        elseif (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) { $error = 'Choisissez un fichier de sauvegarde (.json).'; }
        else {
            $r = BackupService::import($st, (string) file_get_contents($f['tmp_name']), $me);
            if ($r['error'] === null) { header('Location: utilisateurs.php?ok=restored&u=' . $r['users'] . '&s=' . $r['subscriptions'] . '&p=' . $r['payments'] . '&k=' . $r['skipped']); exit(); }
            $error = $r['error'];
        }
    } elseif ($action === 'snapshot_now') {
        $st = UserService::store();
        try { if ($st) { BackupService::snapshot($st, $me); header('Location: utilisateurs.php?ok=snapshot'); exit(); } $error = 'Aucun stockage configuré.'; }
        catch (\Throwable $e) { error_log('[pharmaco][backup] snapshot : ' . $e->getMessage()); $error = 'Sauvegarde impossible : base injoignable.'; }
    } elseif ($action === 'diag') {
        $st = UserService::store();
        try { $diag = $st ? $st->health() : ['error' => 'Aucun stockage configuré (TURSO_DATABASE_URL / TURSO_AUTH_TOKEN).']; }
        catch (\Throwable $e) { error_log('[pharmaco][users] diagnostic : ' . $e->getMessage()); $diag = ['error' => 'Stockage injoignable : ' . $e->getMessage()]; }
    } else { http_response_code(400); $error = 'Action inconnue.'; }
}
$ok = ['created' => 'Utilisateur créé.', 'pages' => 'Pages attribuées mises à jour.', 'deleted' => 'Utilisateur supprimé.', 'snapshot' => 'Sauvegarde enregistrée.',
       'restored' => 'Restauration terminée : ' . (int) ($_GET['u'] ?? 0) . ' compte(s), ' . (int) ($_GET['s'] ?? 0) . ' abonnement(s), ' . (int) ($_GET['p'] ?? 0) . ' transaction(s) ajouté(s) ; ' . (int) ($_GET['k'] ?? 0) . ' élément(s) déjà présent(s) ignoré(s).'][(string) ($_GET['ok'] ?? '')] ?? null;
$snaps = []; try { $sst = UserService::store(); $snaps = $sst ? $sst->snapshots() : []; } catch (\Throwable $e) { error_log('[pharmaco][backup] liste : ' . $e->getMessage()); }

$L = UserService::listAll();
$subs = []; try { $subs = UserService::store() ? UserService::store()->subscriptions() : []; } catch (\Throwable $e) { error_log('[pharmaco][users] abonnements : ' . $e->getMessage()); }
$page_title = 'Gestion des utilisateurs'; $active_page = 'utilisateurs';
include __DIR__ . '/_layout.php';
$roleDesc = ['Super Admin' => 'Accès complet, gestion des utilisateurs', 'Analyste' => 'Consultation et actualisation des données', 'Visualiseur' => 'Consultation seule', 'VIP' => 'Accès après abonnement (tous les modules)'];
$pagesBoxes = function (array $checked, string $idp): string {
    $o = '<div class="pg-grid">';
    foreach (Pages::CATALOG as $k => [$lab, $prem]) {
        $o .= '<label class="pg-opt"><input type="checkbox" name="pages[]" value="' . h($k) . '"' . (in_array($k, $checked, true) ? ' checked' : '') . '> ' . h($lab) . ($prem ? ' <span class="lvl lvl2" title="Module payant : accès sans abonnement si coché">payant</span>' : '') . '</label>';
    }
    return $o . '</div>';
};
?>
<style>.pg-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:6px 14px;margin:6px 0}.pg-opt{display:flex;align-items:center;gap:6px;font-size:.86rem;cursor:pointer}
.pg-edit summary{cursor:pointer;color:var(--accent,#0f6cbd);font-size:.8rem}.pg-edit form{padding:8px 0}</style>
<?php if ($ok): ?><div class="dv-alert dv-alert-success" role="status"><?= h($ok) ?></div><?php endif; ?>
<?php if ($error): ?><div class="dv-alert dv-alert-error" role="alert"><?= h($error) ?></div><?php endif; ?>
<?php if (!$L['configured']): ?><div class="dv-alert dv-alert-error">Base de données des utilisateurs non connectée : définissez <code>TURSO_DATABASE_URL</code> et <code>TURSO_AUTH_TOKEN</code> (intégration Turso de Vercel). Seuls les comptes de <code>APP_USERS_JSON</code> sont actifs.</div>
<?php elseif ($L['error']): ?><div class="dv-alert dv-alert-error"><?= h($L['error']) ?> Seuls les comptes de secours sont affichés.</div><?php endif; ?>

<div class="dv-card" style="margin-bottom:16px">
  <div class="dv-card-header" style="display:flex;justify-content:space-between;align-items:center">
    <span>Utilisateurs (<?= count($L['users']) ?>)</span>
    <button type="button" class="dv-btn dv-btn-primary" onclick="document.getElementById('addBox').hidden=false;document.getElementById('nu').focus()" <?= $L['configured'] ? '' : 'disabled' ?>><i class="bi bi-person-plus"></i> Nouvel utilisateur</button>
  </div>
  <div class="dv-table-wrap"><table class="dv-table">
    <thead><tr><th>Identifiant</th><th>Rôle</th><th>Type de compte</th><th>Pages attribuées</th><th>Origine</th><th>Créé le</th><th>Créé par</th><th></th></tr></thead><tbody>
    <?php foreach ($L['users'] as $u): $self = strcasecmp($u['username'], $me) === 0; ?>
      <tr>
        <td><strong><?= h($u['username']) ?></strong><?= $self ? ' <span class="muted">(vous)</span>' : '' ?></td>
        <td><?= h($u['role']) ?></td>
        <td><?php if (!empty($u['expires_at'])): ?><span class="lvl lvl2">Limité</span> <span class="muted">expire le <?= h(UserService::localTime($u['expires_at'])) ?></span><?php else: ?><span class="lvl lvl1">Permanent</span><?php endif; ?>
          <?php $su = $subs[mb_strtolower($u['username'], 'UTF-8')] ?? null; if ($u['role'] === 'VIP' || $su): ?><div class="muted"><?= $su && $su > gmdate('Y-m-d H:i:s') ? 'Abonnement jusqu’au ' . h(UserService::localTime($su)) : 'Aucun abonnement actif' ?></div><?php endif; ?></td>
        <td style="min-width:200px"><?php $up = Pages::parse($u['pages'] ?? null);
          if ($u['role'] === 'Super Admin'): ?><span class="muted">Toutes (administrateur)</span>
          <?php else: $eff = $up ?? Pages::defaults(); ?>
            <div class="muted" style="font-size:.78rem">Accueil<?php foreach ($eff as $k): ?> · <?= h(Pages::CATALOG[$k][0]) ?><?php endforeach; ?><?= $up === null ? ' <i>(défaut du rôle)</i>' : '' ?></div>
            <?php if ($u['source'] === 'db'): ?><details class="pg-edit"><summary>Modifier</summary>
              <form method="post"><?= Auth::csrfField() ?><input type="hidden" name="action" value="pages"><input type="hidden" name="username" value="<?= h($u['username']) ?>">
                <?= $pagesBoxes($eff, 'e') ?><button class="dv-btn dv-btn-primary" style="padding:3px 10px">Enregistrer</button></form></details><?php endif; ?>
          <?php endif; ?></td>
        <td><?= $u['source'] === 'env' ? '<span class="muted">Configuration serveur</span>' : 'Base de données' ?></td>
        <td class="muted"><?= $u['created_at'] ? h($u['created_at']) . ' UTC' : '—' ?></td>
        <td class="muted"><?= h($u['created_by'] ?: '—') ?></td>
        <td style="text-align:right">
          <?php if ($u['source'] === 'db' && !$self): ?>
          <form method="post" onsubmit="return confirm('Supprimer l\'utilisateur « <?= h(addslashes($u['username'])) ?> » ? Il perdra immédiatement l\'accès.')" style="display:inline">
            <?= Auth::csrfField() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="username" value="<?= h($u['username']) ?>">
            <button class="dv-btn" style="color:#e53e3e" title="Supprimer"><i class="bi bi-trash"></i> Supprimer</button>
          </form>
          <?php else: ?><span class="muted"><?= $self ? '—' : 'verrouillé' ?></span><?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?></tbody></table></div>
</div>

<div class="dv-card" id="addBox" <?= ($error && ($_POST['action'] ?? '') === 'create') ? '' : 'hidden' ?>>
  <div class="dv-card-header">Ajouter un utilisateur</div>
  <form method="post" autocomplete="off" style="max-width:560px"><?= Auth::csrfField() ?><input type="hidden" name="action" value="create">
    <div class="dv-form-group"><label class="dv-label" for="nu">Identifiant</label><input class="dv-input" id="nu" name="username" required minlength="3" maxlength="50" pattern="[A-Za-z0-9._@\-]+" value="<?= h($form['username']) ?>" autocomplete="off"></div>
    <div class="dv-form-group"><label class="dv-label" for="nr">Rôle</label>
      <select class="dv-input" id="nr" name="role"><?php foreach (Auth::ROLES as $r): ?><option value="<?= h($r) ?>" <?= $form['role'] === $r ? 'selected' : '' ?>><?= h($r) ?> — <?= h($roleDesc[$r]) ?></option><?php endforeach; ?></select></div>
    <div class="dv-form-group"><label class="dv-label" for="nt">Type de compte</label>
      <select class="dv-input" id="nt" name="type"><?php foreach (UserService::TYPES as $k => $l): ?><option value="<?= h($k) ?>" <?= $form['type'] === $k ? 'selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></div>
    <div class="dv-form-group" id="nxBox" <?= $form['type'] === 'limite' ? '' : 'hidden' ?>><label class="dv-label" for="nx">Date et heure d’expiration (heure de Madagascar, UTC+3)</label>
      <input class="dv-input" id="nx" name="expires" type="datetime-local" value="<?= h($form['expires']) ?>" <?= $form['type'] === 'limite' ? 'required' : '' ?>>
      <div class="muted">Le compte est supprimé définitivement à cette date : il perd l’accès et disparaît de la liste.</div></div>
    <div class="dv-form-group"><label class="dv-label">Pages attribuées <span class="muted">(le tableau de bord est toujours accessible ; un abonnement actif ouvre tous les modules)</span></label>
      <?= $pagesBoxes($form['pages'], 'n') ?></div>
    <div class="dv-form-group"><label class="dv-label" for="np">Mot de passe (<?= UserService::MIN_PASSWORD ?> caractères minimum)</label><input class="dv-input" id="np" name="password" type="password" required minlength="<?= UserService::MIN_PASSWORD ?>" maxlength="1024" autocomplete="new-password"></div>
    <div class="dv-form-group"><label class="dv-label" for="nc">Confirmer le mot de passe</label><input class="dv-input" id="nc" name="confirm" type="password" required minlength="<?= UserService::MIN_PASSWORD ?>" maxlength="1024" autocomplete="new-password"></div>
    <div style="display:flex;gap:8px;margin-top:8px"><button class="dv-btn dv-btn-primary">Créer l'utilisateur</button><button type="button" class="dv-btn" onclick="document.getElementById('addBox').hidden=true">Annuler</button></div>
  </form>
</div>
<div class="dv-card" style="margin-top:16px">
  <div class="dv-card-header">Stockage des comptes</div>
  <div style="padding:14px">
    <p class="muted" style="margin-top:0">Les comptes créés ici sont écrits dans la base distante Turso (persistante : ils survivent aux redéploiements et aux redémarrages). Le test ci-dessous écrit puis relit une valeur réelle dans cette base.</p>
    <form method="post"><?= Auth::csrfField() ?><input type="hidden" name="action" value="diag"><button class="dv-btn"><i class="bi bi-shield-check"></i> Tester la persistance</button></form>
    <?php if ($diag): ?>
      <?php if (isset($diag['error'])): ?><div class="dv-alert dv-alert-error" style="margin-top:10px"><?= h($diag['error']) ?></div>
      <?php else: ?><div class="dv-alert <?= $diag['roundtrip'] ? 'dv-alert-success' : 'dv-alert-error' ?>" style="margin-top:10px">
        <?= $diag['roundtrip'] ? 'Écriture et relecture réussies.' : 'ÉCHEC : la valeur écrite n’a pas été relue.' ?>
        Stockage : <?= h($diag['backend']) ?> · hôte : <?= h($diag['host']) ?> · comptes en base : <?= (int) $diag['users'] ?> · <?= (int) $diag['ms'] ?> ms</div><?php endif; ?>
    <?php endif; ?>
  </div>
</div>
<div class="dv-card" style="margin-top:16px">
  <div class="dv-card-header">Sauvegarde et restauration</div>
  <div style="padding:14px">
    <p class="muted" style="margin-top:0">Comptes, abonnements VIP et transactions MVola sont stockés dans la base Turso, hors du site : ils ne sont pas touchés par un redéploiement. Une sauvegarde automatique est enregistrée chaque nuit (14 conservées). Pour une copie hors ligne, téléchargez la sauvegarde ci-dessous.
      <b>Le fichier contient les empreintes des mots de passe : gardez-le en lieu sûr.</b></p>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <form method="post"><?= Auth::csrfField() ?><input type="hidden" name="action" value="export"><button class="dv-btn"><i class="bi bi-download"></i> Télécharger la sauvegarde</button></form>
      <form method="post"><?= Auth::csrfField() ?><input type="hidden" name="action" value="snapshot_now"><button class="dv-btn"><i class="bi bi-save"></i> Sauvegarder maintenant</button></form>
    </div>
    <form method="post" enctype="multipart/form-data" style="margin-top:12px;display:flex;gap:8px;align-items:center;flex-wrap:wrap"><?= Auth::csrfField() ?><input type="hidden" name="action" value="import">
      <input type="file" name="backup" accept="application/json,.json" required aria-label="Fichier de sauvegarde">
      <button class="dv-btn" onclick="return confirm('Restaurer depuis ce fichier ? Les données manquantes sont ajoutées, rien n\'est supprimé ni écrasé.')"><i class="bi bi-upload"></i> Restaurer (fusion)</button></form>
    <?php if ($snaps): ?><table class="dv-table" style="margin-top:12px"><thead><tr><th>Sauvegarde (UTC)</th><th>Par</th><th>Comptes</th><th>Transactions</th><th></th></tr></thead><tbody>
      <?php foreach ($snaps as $sn): ?><tr><td><?= h($sn['created_at']) ?></td><td class="muted"><?= h($sn['created_by']) ?></td><td><?= (int) $sn['users'] ?></td><td><?= (int) $sn['payments'] ?></td>
        <td><form method="post"><?= Auth::csrfField() ?><input type="hidden" name="action" value="snapshot_dl"><input type="hidden" name="id" value="<?= h($sn['id']) ?>"><button class="dv-btn" style="padding:2px 8px">Télécharger</button></form></td></tr><?php endforeach; ?></tbody></table>
    <?php else: ?><p class="muted" style="margin-bottom:0">Aucune sauvegarde automatique enregistrée pour l’instant.</p><?php endif; ?>
  </div>
</div>
<script>
(function(){const t=document.getElementById('nt'),b=document.getElementById('nxBox'),x=document.getElementById('nx');
 const f=()=>{const on=t.value==='limite';b.hidden=!on;x.required=on;};t.addEventListener('change',f);f();})();
</script>
<?php include __DIR__ . '/_footer.php'; ?>
