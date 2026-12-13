<?php
declare(strict_types=1);
/**
 * api/ml.php — service « Prévisions & machine learning » (fonction serverless distincte du site).
 * Le site s'affiche sans attendre : chaque bloc est demandé ici en JSON (/ml/forecast, /ml/hotspots, /ml/regression, /ml/models)
 * ou en CSV (/ml/export?section=…). Les calculs lourds n'occupent donc jamais la fonction qui sert les pages.
 */
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Auth\Auth;
use Pharmaco\Services\{ServiceFactory, PrevisionsService};

header('X-Content-Type-Options: nosniff'); header('Cache-Control: private, no-store'); header('Content-Type: application/json; charset=utf-8');
$fail = static function (int $code, string $msg): never { http_response_code($code); echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE); exit; };
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { $fail(405, 'Méthode non autorisée.'); }
$site = strtolower((string) ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? 'same-origin'));
if (!in_array($site, ['same-origin', 'none'], true)) { $fail(403, 'Requête inter-sites refusée.'); }
if (!Auth::session() || !\Pharmaco\Users\UserService::profile((string) Auth::user())['ok']) { $fail(401, 'Session expirée : reconnectez-vous.'); }
if (!Auth::canPage('previsions')) { $fail(403, 'Accès refusé.'); }

$part = (string) ($_GET['part'] ?? ''); unset($_GET['part']);
$isExport = $part === 'export'; $sections = ['forecast', 'hotspots', 'regression', 'model', 'forest'];
if (!$isExport && !in_array($part, PrevisionsService::PARTS, true)) { $fail(404, 'Bloc inconnu.'); }
$ctx = ServiceFactory::context([]);
$P = PrevisionsService::params($_GET, $ctx, Auth::can('Super Admin', 'Analyste'));
if ($P === null) { $fail(503, $ctx['error'] ?? 'Données indisponibles.'); }

try {
    if ($isExport) {
        $sec = (string) ($_GET['section'] ?? ''); if (!in_array($sec, $sections, true)) { $fail(400, 'Section inconnue.'); }
        $csv = PrevisionsService::csv($sec, $P, (string) Auth::user()); if ($csv === null) { $fail(400, 'Section inconnue.'); }
        error_log('[pharmaco][export] ' . json_encode(['module' => 'previsions', 'section' => $sec, 'format' => 'csv', 'user' => Auth::user(), 'role' => Auth::role(), 'filters' => $P['f'], 'at' => date('c')], JSON_UNESCAPED_UNICODE));
        header('Content-Type: text/csv; charset=utf-8'); header('Content-Disposition: attachment; filename="previsions_' . $sec . '_' . date('Ymd') . '.csv"'); echo $csv; exit;
    }
    // bloc lourd : si l'appelant demande « seulement le cache », on ne calcule rien
    if ($part === 'models' && ($_GET['cached'] ?? '') === '1' && !PrevisionsService::isCached('models', $P)) { echo json_encode(['cached' => false, 'html' => '', 'data' => null]); exit; }
    echo json_encode(PrevisionsService::run($part, $P), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
} catch (\Throwable $e) {
    error_log('[pharmaco][ml] ' . $e->getMessage());
    $fail(500, 'Calcul impossible pour le moment.');
}
