<?php
declare(strict_types=1);
namespace Pharmaco\Services;

use Pharmaco\Sheets\{FixtureSheetsSource, GoogleSheetsSource, SheetsSource};

/** Point d'accès unique des pages : construit la source, charge le dataset, applique les filtres validés. */
final class ServiceFactory
{
    public static function source(): SheetsSource {
        $fx = env_get('SHEETS_FIXTURE');
        if ($fx && env_get('APP_ENV') === 'local' && is_file($fx)) { return new FixtureSheetsSource($fx); }   // développement/tests uniquement
        return GoogleSheetsSource::fromEnv();
    }

    public static function context(array $query = [], bool $force = false): DatasetContext {
        $f = [];
        foreach (['from', 'to'] as $k) { if (!empty($query[$k]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $query[$k])) { $f[$k] = (string) $query[$k]; } }
        try {
            $full = (new MpoxDataset())->load(self::source(), $force);
        } catch (\Throwable $e) {
            $error = 'Impossible de lire le Google Sheet. Vérifiez la configuration (GOOGLE_SA_JSON_B64, partage du Sheet avec le compte de service, onglet).';
            error_log('[pharmaco] ' . $e->getMessage());
            return new DatasetContext(error: $error);
        }
        $regions = $full->distinct('region');
        if (!empty($query['region']) && in_array((string) $query['region'], $regions, true)) { $f['region'] = (string) $query['region']; }
        return new DatasetContext(full: $full, filters: $f, regions: $regions, ds: $f ? $full->filter($f) : $full);
    }
}
