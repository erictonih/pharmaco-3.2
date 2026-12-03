<?php
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\AuthService;
use Pharmaco\Services\ServiceFactory;
$auth = new AuthService();
$auth->requireRole('Super Admin', 'Analyste');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { header('Location: index.php'); exit(); }
$auth->csrfCheck();
ServiceFactory::context([], true);                       // force le rechargement depuis le Google Sheet
$allowed = ['index.php', 'situation.php', 'carte.php', 'alertes.php', 'rapport.php', 'sitrep.php'];
$back = basename((string) ($_POST['back'] ?? 'index.php'));
header('Location: ' . (in_array($back, $allowed, true) ? $back : 'index.php'));
