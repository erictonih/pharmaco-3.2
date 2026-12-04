<?php
declare(strict_types=1);
namespace Pharmaco\Services;

use DateTimeImmutable;

/**
 * Taux d'attaque par district = cas / population × 100 000 (populations : config/district_population.json).
 * Les noms de districts du Google Sheet sont rattachés aux districts de la liste de populations (casse, accents, « I/II »,
 * variantes d'écriture) ; les cas dont le district n'est pas reconnu sont comptés à part (jamais perdus ni inventés).
 * Aucun lissage ni modèle : taux brut, IC95 % de Byar (loi de Poisson).
 */
final class AttackRateService
{
    public const BASES = ['confirmed' => 'Cas confirmés', 'cp' => 'Confirmés + probables', 'all' => 'Tous les cas notifiés'];
    public const PER = 100000;
    /** Variantes d'écriture du Sheet → clé de la liste de populations. */
    private const ALIASES = ['toliaryi' => 'toliarai', 'antanimorasud' => 'antanimoraatsimo', 'amboasarysud' => 'amboasaryatsimo', 'saintemarie' => 'saintemarie'];

    /** @var array<string,array{name:string,pop:int}> clé normalisée => district */
    private array $pop = [];
    /** @var array<string,string> clé district => région (la plus fréquente dans le Sheet complet) */
    private array $regionOf = [];

    public function __construct(private MpoxDataset $ds, ?MpoxDataset $full = null, ?string $file = null) {
        $file ??= dirname(__DIR__, 2) . '/config/district_population.json';
        $j = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        foreach (($j['populations'] ?? []) as $name => $p) { $this->pop[self::norm((string) $name)] = ['name' => (string) $name, 'pop' => (int) $p]; }
        $cnt = [];
        foreach (($full ?? $ds)->cases as $c) {
            $k = $this->match((string) $c['district']); if ($k === null || $c['region'] === '' || $c['region'] === 'Non renseigné') { continue; }
            $cnt[$k][$c['region']] = ($cnt[$k][$c['region']] ?? 0) + 1;
        }
        foreach ($cnt as $k => $r) { arsort($r); $this->regionOf[$k] = (string) array_key_first($r); }
    }

    public static function norm(string $s): string {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s); $s = $t !== false && $t !== '' ? $t : $s;
        $k = (string) preg_replace('/[^a-z0-9]+/', '', $s);
        $k = (string) preg_replace('/(?<=[a-z])1$/', 'i', $k);
        $k = (string) preg_replace('/(?<=[a-z])2$/', 'ii', $k);
        return self::ALIASES[$k] ?? $k;
    }
    public function match(string $district): ?string { $k = self::norm($district); return isset($this->pop[$k]) ? $k : null; }
    public function available(): bool { return $this->pop !== []; }

    /** IC95 % de Byar pour k événements, en taux pour 100 000. @return array{0:float,1:float} */
    public static function byar(int $k, int $pop): array {
        if ($pop <= 0) { return [0.0, 0.0]; }
        $lo = $k === 0 ? 0.0 : $k * (1 - 1 / (9 * $k) - 1.96 / (3 * sqrt($k))) ** 3;
        $k1 = $k + 1; $hi = $k1 * (1 - 1 / (9 * $k1) + 1.96 / (3 * sqrt($k1))) ** 3;
        return [round(max(0.0, $lo) / $pop * self::PER, 2), round($hi / $pop * self::PER, 2)];
    }

    private static function counts(string $status, string $basis): bool {
        return $basis === 'all' || $status === 'confirmed' || ($basis === 'cp' && $status === 'probable');
    }

    /** @return array<string,mixed> */
    public function compute(string $basis = 'confirmed', ?string $region = null): array {
        $basis = isset(self::BASES[$basis]) ? $basis : 'confirmed';
        // périmètre : districts de la région filtrée (rattachés via le Sheet), sinon tout le pays
        $scope = [];
        foreach ($this->pop as $k => $d) { if ($region === null || $region === '' || ($this->regionOf[$k] ?? null) === $region) { $scope[$k] = $d; } }
        $popTotal = array_sum(array_column($scope, 'pop'));
        $per = []; $weeks = []; $unmatched = 0; $used = 0; $noWeek = 0;
        foreach ($this->ds->cases as $c) {
            if (!self::counts((string) $c['status'], $basis)) { continue; }
            $k = $this->match((string) $c['district']);
            if ($k === null || !isset($scope[$k])) { $unmatched++; continue; }
            $used++;
            $per[$k] = ($per[$k] ?? 0) + 1;
            if ($c['week'] === null) { $noWeek++; continue; }
            $weeks[$c['week']][$k] = ($weeks[$c['week']][$k] ?? 0) + 1;
        }
        ksort($weeks);
        // semaines continues (sans trou)
        $labels = [];
        if ($weeks) {
            $ks = array_keys($weeks);
            [$y1, $w1] = array_map('intval', explode('-W', $ks[0])); [$y2, $w2] = array_map('intval', explode('-W', end($ks)));
            $cur = (new DateTimeImmutable())->setISODate($y1, $w1); $end = (new DateTimeImmutable())->setISODate($y2, $w2);
            for ($i = 0; $cur <= $end && $i < 600; $i++, $cur = $cur->modify('+1 week')) { $labels[] = $cur->format('o') . '-W' . $cur->format('W'); }
        }
        // districts
        $rows = [];
        foreach ($per as $k => $n) {
            $d = $scope[$k]; [$lo, $hi] = self::byar($n, $d['pop']);
            $rows[] = ['key' => $k, 'name' => $d['name'], 'region' => $this->regionOf[$k] ?? '', 'pop' => $d['pop'], 'cases' => $n,
                       'rate' => round($n / $d['pop'] * self::PER, 2), 'lo' => $lo, 'hi' => $hi];
        }
        usort($rows, fn($a, $b) => $b['rate'] <=> $a['rate'] ?: strcmp($a['name'], $b['name']));
        // courbe nationale (périmètre) : incidence hebdomadaire et taux cumulé
        $wk = []; $cum = []; $run = 0;
        foreach ($labels as $w) { $n = array_sum($weeks[$w] ?? []); $run += $n; $wk[] = round($n / max(1, $popTotal) * self::PER, 3); $cum[] = round($run / max(1, $popTotal) * self::PER, 3); }
        // courbes cumulées des districts les plus touchés
        $curves = [];
        foreach (array_slice($rows, 0, 8) as $r) {
            $run = 0; $ser = [];
            foreach ($labels as $w) { $run += $weeks[$w][$r['key']] ?? 0; $ser[] = round($run / $r['pop'] * self::PER, 3); }
            $curves[] = ['name' => $r['name'], 'values' => $ser];
        }
        $nat = ['cases' => $used, 'pop' => $popTotal, 'rate' => $popTotal > 0 ? round($used / $popTotal * self::PER, 2) : null];
        if ($popTotal > 0) { [$nat['lo'], $nat['hi']] = self::byar($used, $popTotal); }
        return [
            'available' => $this->available(), 'basis' => $basis, 'basis_label' => self::BASES[$basis], 'per' => self::PER,
            'national' => $nat, 'districts' => $rows, 'districts_in_scope' => count($scope), 'districts_with_cases' => count($rows),
            'weeks' => ['labels' => $labels, 'weekly_rate' => $wk, 'cumulative_rate' => $cum], 'curves' => $curves,
            'unmatched_cases' => $unmatched, 'cases_without_week' => $noWeek,
            'note' => $region ? 'Périmètre limité aux districts rattachés à la région « ' . $region . ' » d’après le Sheet (un district sans aucun cas notifié n’y est pas rattachable).' : null,
        ];
    }
}
