<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\AuthService;
$auth = new AuthService();
$role = $auth->role() ?: 'non défini';
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<base href="/">
<title>Accès refusé — DVSSER</title>
<link rel="stylesheet" href="dvsser-theme.css">
<style>
  *{margin:0;padding:0;box-sizing:border-box}
  body{
    min-height:100vh;display:flex;align-items:center;justify-content:center;
    background:var(--bg-main,#f0f4f8);font-family:'Inter',system-ui,sans-serif;
    color:var(--text-primary,#0d1b2a);
  }
  .card{
    background:var(--bg-card,#fff);border-radius:24px;padding:56px 48px;
    text-align:center;max-width:420px;width:90%;
    box-shadow:0 8px 40px rgba(0,0,0,.08);
    border:1px solid var(--border,#e2eaf2);
  }
  .icon{font-size:4rem;margin-bottom:20px}
  h1{font-family:'Inter',system-ui,sans-serif;font-size:1.6rem;color:#0a1628;margin-bottom:12px}
  p{color:var(--text-muted,#64748b);line-height:1.6;font-size:.95rem;margin-bottom:28px}
  .role-badge{
    display:inline-block;background:var(--accent-soft,#fff4e6);color:var(--text-secondary,#c47d00);
    border:1px solid #fcd29e;border-radius:8px;
    padding:4px 12px;font-size:.8rem;font-weight:600;margin-bottom:24px;
  }
  .btn{
    display:inline-block;background:var(--accent,#0a6cbc);color:#fff;
    padding:12px 28px;border-radius:12px;text-decoration:none;
    font-weight:600;font-size:.9rem;transition:background .2s;
  }
  .btn:hover{background:var(--accent-hover,#0556a4)}
  .btn-ghost{
    display:inline-block;color:var(--text-muted,#64748b);padding:12px 20px;
    text-decoration:none;font-size:.85rem;margin-left:8px;
  }
</style>
</head>
<body>
<div class="card">
  <div class="icon">🔒</div>
  <div class="role-badge">Accès restreint</div>
  <h1>Page non autorisée</h1>
  <p>Votre rôle <strong><?= h($role) ?></strong>
     ne dispose pas des droits nécessaires pour accéder à cette section.</p>
  <a href="index.php" class="btn">← Tableau de bord</a>
  <a href="javascript:history.back()" class="btn-ghost">Retour</a>
</div>
</body>
</html>
