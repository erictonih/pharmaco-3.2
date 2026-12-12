<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Districts « en hausse » : cas des 4 dernières semaines complètes vs 4 semaines précédentes (par date de notification ISO).
 * Sous l'hypothèse nulle de stabilité, le nombre de cas récents parmi (récents + précédents) suit une loi binomiale(n, 0,5) → test exact bilatéral,
 * corrigé pour les comparaisons multiples (Benjamini-Hochberg). Descriptif : la « projection » prolonge simplement le niveau récent.
 */
final class HotspotService
{
    public const WINDOW = 4;
    public const MIN_TOTAL = 5;     // récents + précédents minimum pour tester un district
    public const MIN_RECENT = 3;    // cas récents minimum pour parler de « hausse »

    private static function weekIndex(string $w): int { [$y, $n] = array_map('intval', explode('-W', $w)); return (int) ((new \DateTimeImmutable())->setISODate($y, $n)->getTimestamp() / 604800); }

    /** @param list<array> $cases cas normalisés ; @param int $trim dernières semaines ignorées (notification incomplète) */
    public static function run(array $cases, int $trim = 1, ?string $lastWeek = null): array {
        $trim = max(0, min(4, $trim)); $W = self::WINDOW; $weeks = [];
        foreach ($cases as $c) { if ($c['week'] !== null) { $weeks[] = self::weekIndex($c['week']); } }
        if (!$weeks) { return ['ok' => false, 'rows' => [], 'warnings' => ['Aucune date de notification exploitable.']]; }
        $end = max($weeks) - $trim; $rs = $end - $W + 1; $ps = $rs - $W;
        $by = [];
        foreach ($cases as $c) {
            if ($c['week'] === null) { continue; } $i = self::weekIndex($c['week']); $d = $c['district'];
            if ($d === 'Non renseigné' || $d === '') { continue; }
            $by[$d] ??= ['district' => $d, 'region' => $c['region'], 'recent' => 0, 'prior' => 0, 'total' => 0];
            $by[$d]['total']++;
            if ($i >= $rs && $i <= $end) { $by[$d]['recent']++; } elseif ($i >= $ps && $i < $rs) { $by[$d]['prior']++; }
        }
        $rows = array_values(array_filter($by, fn($r) => $r['recent'] + $r['prior'] > 0));
        $pv = [];
        foreach ($rows as $k => $r) { $n = $r['recent'] + $r['prior']; $pv[$k] = $n >= self::MIN_TOTAL ? StatsService::binomHalf($r['recent'], $n) : null; }
        $q = StatsService::bh($pv);
        foreach ($rows as $k => &$r) {
            $r['p'] = $pv[$k]; $r['q'] = $q[$k]; $r['ratio'] = $r['prior'] > 0 ? $r['recent'] / $r['prior'] : null;
            $r['status'] = $r['p'] === null ? 'peu de cas' : ($r['q'] < 0.05 && $r['recent'] > $r['prior'] && $r['recent'] >= self::MIN_RECENT ? 'en hausse' : ($r['q'] < 0.05 && $r['recent'] < $r['prior'] ? 'en baisse' : 'stable / indéterminé'));
            $r['next4'] = $r['recent'];
        } unset($r);
        usort($rows, fn($a, $b) => [$b['status'] === 'en hausse', $b['recent']] <=> [$a['status'] === 'en hausse', $a['recent']]);
        $label = fn(int $i) => (new \DateTimeImmutable('@' . ($i * 604800 + 3 * 86400)))->format('o-\WW');
        $w = ['ok' => true, 'rows' => $rows, 'recent_from' => $label($rs), 'recent_to' => $label($end), 'prior_from' => $label($ps), 'prior_to' => $label($rs - 1), 'tested' => count(array_filter($pv, fn($v) => $v !== null)), 'warnings' => []];
        $w['n_up'] = count(array_filter($rows, fn($r) => $r['status'] === 'en hausse')); $w['n_down'] = count(array_filter($rows, fn($r) => $r['status'] === 'en baisse'));
        return $w;
    }

    public static function csv(array $res, array $filters, string $user): string {
        $o = fopen('php://temp', 'r+'); fwrite($o, "\xEF\xBB\xBF");
        fwrite($o, '# Districts en hausse (exploratoire) : ' . ($res['recent_from'] ?? '') . ' → ' . ($res['recent_to'] ?? '') . ' vs ' . ($res['prior_from'] ?? '') . ' → ' . ($res['prior_to'] ?? '') . ' ; généré par ' . $user . ' le ' . date('Y-m-d H:i') . "\n");
        foreach ($filters as $k => $v) { fwrite($o, '# ' . $k . ' : ' . $v . "\n"); }
        fputcsv($o, ['district', 'region', 'cas_recents', 'cas_precedents', 'rapport', 'p', 'q_BH', 'statut'], ';');
        foreach ($res['rows'] ?? [] as $r) { fputcsv($o, [$r['district'], $r['region'], $r['recent'], $r['prior'], $r['ratio'] !== null ? round($r['ratio'], 2) : '', $r['p'] !== null ? round($r['p'], 5) : '', $r['q'] !== null ? round($r['q'], 5) : '', $r['status']], ';'); }
        rewind($o); return (string) stream_get_contents($o);
    }
}
