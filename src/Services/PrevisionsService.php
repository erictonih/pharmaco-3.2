<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Service « Prévisions & ML » exécuté à part de la page (api/ml.php, fonction serverless dédiée) :
 * la page s'affiche instantanément, chaque bloc est calculé à la demande puis mis en cache (10 min).
 */
final class PrevisionsService
{
    public const PARTS = ['forecast', 'hotspots', 'regression', 'models'];
    public const TTL = 600;

    /** Paramètres normalisés (filtres + options) ; null si les données sont indisponibles. */
    public static function params(array $get, array $ctx, bool $canIntimate): ?array {
        if (!$ctx['full']) { return null; }
        $g = static fn(string $k): string => isset($get[$k]) && is_string($get[$k]) ? trim($get[$k]) : '';
        $full = $ctx['full']; $f = [];
        foreach (['from', 'to'] as $k) { if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $g($k))) { $f[$k] = $g($k); } }
        if (isset($f['from'], $f['to']) && $f['from'] > $f['to']) { [$f['from'], $f['to']] = [$f['to'], $f['from']]; }
        if ($g('region') !== '' && in_array($g('region'), $ctx['regions'], true)) { $f['region'] = $g('region'); }
        $districts = $full->filter(array_intersect_key($f, ['region' => 1]))->distinct('district');
        if ($g('district') !== '' && in_array($g('district'), $districts, true)) { $f['district'] = $g('district'); }
        $P = ['f' => $f, 'full' => $full, 'districts' => $districts, 'intimate' => $canIntimate,
            'base' => in_array($g('base'), ['all', 'confirmed'], true) ? $g('base') : 'all',
            'hz' => max(1, min(8, (int) ($g('h') ?: 4))), 'trim' => in_array($g('trim'), ['0', '1', '2'], true) ? (int) $g('trim') : 1,
            'regN' => in_array($g('reg_n'), ['0', '12', '26'], true) ? (int) $g('reg_n') : 26, 'dlog' => $g('dl') === 'log',
            'trees' => in_array($g('trees'), ['50', '100', '200'], true) ? (int) $g('trees') : 100,
            'out' => isset(AssociationService::OUTCOMES[$g('out')]) ? $g('out') : 'hosp'];
        $P['ds'] = $f ? $full->filter($f) : $full; $P['dmin'] = $full->firstDate(); $P['dmax'] = $full->lastDate();
        $P['qs'] = $f + ['base' => $P['base'], 'h' => $P['hz'], 'trim' => $P['trim'], 'reg_n' => $P['regN'], 'dl' => $P['dlog'] ? 'log' : 'raw', 'trees' => $P['trees'], 'out' => $P['out']];
        $P['flt'] = ['Période (date de notification)' => ($f['from'] ?? '…') . ' → ' . ($f['to'] ?? '…'), 'Région' => $f['region'] ?? '(toutes)', 'District' => $f['district'] ?? '(tous)',
            'Base' => $P['base'] === 'confirmed' ? 'cas confirmés' : 'tous les cas', 'Semaines récentes écartées' => (string) $P['trim'], 'Fenêtre de régression (sem.)' => $P['regN'] ?: 'toutes'];
        return $P;
    }

    private static function weekly(array $P): array {
        $ts = (new EpiAnalyticsService($P['ds']))->timeSeries()['weeks'];
        return array_combine($ts['labels'], $ts[$P['base'] === 'confirmed' ? 'confirmed' : 'total']);
    }
    private static function view(string $name, array $vars): string {
        extract($vars, EXTR_SKIP); ob_start(); include __DIR__ . '/../../app/_prev_' . $name . '.php'; return (string) ob_get_clean();
    }
    private static function cacheFile(string $part, array $P): string {
        $k = ['part' => $part, 'qs' => $P['qs'], 'intimate' => $P['intimate'], 'v' => 3, 'data' => self::dataSig($P['full'])];
        if ($part !== 'models') { unset($k['qs']['out'], $k['qs']['trees']); }
        if ($part === 'forecast' || $part === 'hotspots') { unset($k['qs']['reg_n'], $k['qs']['dl']); }
        return cache_dir() . '/prev_' . hash('sha256', json_encode($k)) . '.json';
    }
    /** Empreinte des données : le cache ne survit pas à une mise à jour du Google Sheet. */
    private static function dataSig(MpoxDataset $d): string {
        static $memo = []; $id = spl_object_id($d); if (isset($memo[$id])) { return $memo[$id]; }
        $h = hash_init('crc32b'); foreach ($d->cases as $c) { hash_update($h, ($c['week'] ?? '') . '|' . ($c['district'] ?? '') . '|' . ($c['status'] ?? '') . '|' . ($c['outcome'] ?? '') . '|' . ($c['age'] ?? '') . '|' . ($c['clin'] ?? '')); }
        return $memo[$id] = count($d->cases) . '-' . hash_final($h);
    }
    public static function isCached(string $part, array $P): bool { $c = self::cacheFile($part, $P); return is_file($c) && filemtime($c) > time() - self::TTL; }

    /** @return array{html:string,data:mixed,cached:bool} */
    public static function run(string $part, array $P): array {
        $cf = self::cacheFile($part, $P);
        if (self::isCached($part, $P)) { $j = json_decode((string) @file_get_contents($cf), true); if (is_array($j)) { return $j + ['cached' => true]; } }
        $r = match ($part) { 'forecast' => self::forecast($P), 'hotspots' => self::hotspots($P), 'regression' => self::regression($P), default => self::models($P) };
        $r['meta'] = ['n' => count($P['ds']->cases), 'from' => $P['f']['from'] ?? $P['dmin'], 'to' => $P['f']['to'] ?? $P['dmax']];
        @file_put_contents($cf, json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), LOCK_EX);
        return $r + ['cached' => false];
    }

    private static function forecast(array $P): array {
        $fc = ForecastService::run(self::weekly($P), $P['hz'], $P['trim']);
        return ['html' => self::view('forecast', ['fc' => $fc, 'P' => $P]), 'data' => $fc['ok'] ? ['labels' => $fc['labels'], 'obs' => $fc['observed'], 'fc' => $fc['forecast']] : null];
    }
    private static function hotspots(array $P): array {
        $ds = isset($P['f']['district']) ? $P['full']->filter(array_diff_key($P['f'], ['district' => 1])) : $P['ds'];
        $hs = HotspotService::run($ds->cases, $P['trim']);
        return ['html' => self::view('hotspots', ['hs' => $hs, 'P' => $P]), 'data' => $hs['ok'] ? array_map(fn($r) => ['d' => $r['district'], 'r' => $r['recent'], 'p' => $r['prior']], array_slice($hs['rows'], 0, 12)) : []];
    }
    private static function regression(array $P): array {
        $fc = ForecastService::run(self::weekly($P), $P['hz'], $P['trim']);
        $trend = LinearModelService::trend($fc['labels'], $fc['observed'], $P['regN'], $P['hz']);
        $delay = LinearModelService::delayModel($P['ds']->cases, $P['dlog']);
        $T = null; if ($trend['ok']) { $F = $trend['fit']; $T = ['obs' => $trend['obs'], 'line' => $trend['line'], 'res' => array_map(null, $F['fitted'], $F['resid']), 'qq' => $F['qq']]; }
        $D = null;
        if ($delay['ok']) { $F = $delay['fit']; $n = count($F['fitted']); $st = max(1, (int) ceil($n / 500)); $D = ['coef' => array_slice($F['coef'], 1), 'obs' => [], 'res' => [], 'qq' => []];
            for ($i = 0; $i < $n; $i += $st) { $D['obs'][] = [$F['fitted'][$i], $F['fitted'][$i] + $F['resid'][$i]]; $D['res'][] = [$F['fitted'][$i], $F['resid'][$i]]; }
            foreach ($F['qq'] as $i => $q) { if ($i % $st === 0) { $D['qq'][] = [$q['q'], $q['r']]; } } }
        return ['html' => self::view('regression', ['trend' => $trend, 'delay' => $delay, 'P' => $P]), 'data' => ['trend' => $T, 'delay' => $D, 'log' => $P['dlog']]];
    }
    private static function models(array $P): array {
        $svc = new SymptomAnalytics($P['ds'], $P['intimate']); $rows = $svc->statRows(); $sym = $svc->statSymptoms();
        $clf = ClassifierService::run($rows, $sym, $P['out']); $rf = ForestService::run($rows, $sym, $P['out'], ['trees' => $P['trees']]);
        $data = ['clf' => $clf['ok'] ? ['cal' => $clf['calibration'], 'imp' => array_slice($clf['importance'], 0, 10), 'coef' => $clf['coef'], 'roc' => $clf['roc'], 'b0' => $clf['intercept'], 'useful' => $clf['useful']] : null,
                 'rf' => $rf['ok'] ? ['roc' => $rf['roc'], 'cal' => $rf['calibration'], 'imp' => array_slice($rf['importance'], 0, 10), 'pd' => $rf['pd'], 'tree' => $rf['tree']] : null];
        return ['html' => self::view('models', ['clf' => $clf, 'rf' => $rf, 'P' => $P]), 'data' => $data];
    }

    /** Export CSV d'une section (agrégats uniquement). */
    public static function csv(string $section, array $P, string $user): ?string {
        $flt = $P['flt'];
        switch ($section) {
            case 'forecast': return ForecastService::csv(ForecastService::run(self::weekly($P), $P['hz'], $P['trim']), $flt, $user);
            case 'hotspots':
                $ds = isset($P['f']['district']) ? $P['full']->filter(array_diff_key($P['f'], ['district' => 1])) : $P['ds'];
                return HotspotService::csv(HotspotService::run($ds->cases, $P['trim']), $flt, $user);
            case 'regression':
                $fc = ForecastService::run(self::weekly($P), $P['hz'], $P['trim']);
                return LinearModelService::csv(LinearModelService::trend($fc['labels'], $fc['observed'], $P['regN'], $P['hz']), LinearModelService::delayModel($P['ds']->cases, $P['dlog']), $flt, $user);
            case 'model': case 'forest':
                $svc = new SymptomAnalytics($P['ds'], $P['intimate']); $rows = $svc->statRows(); $sym = $svc->statSymptoms();
                return $section === 'model' ? ClassifierService::csv(ClassifierService::run($rows, $sym, $P['out']), $flt, $user) : ForestService::csv(ForestService::run($rows, $sym, $P['out'], ['trees' => $P['trees']]), $flt, $user);
        }
        return null;
    }
}
