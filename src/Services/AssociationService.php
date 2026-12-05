<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Associations exposition × issue (OR, RR, p-value, IC95 %) à partir des cas filtrés. Descriptif et exploratoire :
 * résultats bruts (ou ajustés Mantel-Haenszel sur le sexe ou la tranche d'âge), non causaux. « Signe non mentionné » = inconnu, pas « absent ».
 * Chaque ligne est un tableau 2×2 agrégé : aucune donnée individuelle ni texte libre en sortie.
 */
final class AssociationService
{
    public const OUTCOMES = [
        'hosp'      => ['Hospitalisation', 'hospitalisation'],
        'death'     => ['Décès', 'décès'],
        'confirmed' => ['Confirmation biologique (positif vs négatif)', 'confirmation biologique'],
    ];
    public const ADJUST = ['none' => 'Aucun (OR bruts)', 'sex' => 'Sexe (Mantel-Haenszel)', 'age' => 'Tranche d\'âge (Mantel-Haenszel)'];
    public const FAMILIES = ['signs' => 'Signes cliniques', 'factors' => 'Facteurs (sexe, âge, VIH, vaccination)', 'both' => 'Signes et facteurs'];

    /** Issue d'un cas : true = événement, false = pas d'événement, null = exclu du calcul. */
    private static function outcome(string $o, array $c): ?bool {
        return match ($o) {
            'hosp' => (bool) $c['hospitalised'],
            'death' => $c['outcome'] === 'unknown' ? null : $c['outcome'] === 'deceased',
            'confirmed' => $c['status'] === 'confirmed' ? true : ($c['status'] === 'negative' ? false : null),
            default => null,
        };
    }

    /**
     * @param array $rows lignes de SymptomAnalytics::statRows()
     * @param array<string,string> $symptoms id => libellé
     * @return array<string,mixed>
     */
    public static function compute(array $rows, array $symptoms, string $outcome = 'hosp', string $adjust = 'none', string $family = 'signs'): array {
        $outcome = isset(self::OUTCOMES[$outcome]) ? $outcome : 'hosp'; $adjust = isset(self::ADJUST[$adjust]) ? $adjust : 'none'; $family = isset(self::FAMILIES[$family]) ? $family : 'signs';
        $exposures = [];     // [id, groupe, libellé, fn(row): ?bool (true = exposé, false = non exposé, null = exclu), seulement les cas avec description ?]
        if ($family !== 'factors') {
            foreach ($symptoms as $id => $lab) { $exposures[] = ['sign:' . $id, 'Signe clinique', $lab . ' (mentionné vs non mentionné)', fn($r) => $r['desc'] ? isset($r['pres'][$id]) : null, null]; }
        }
        if ($family !== 'signs') {
            $exposures[] = ['f:sex', 'Facteur', 'Sexe féminin (vs masculin)', fn($r) => $r['c']['sex'] === 'F' ? true : ($r['c']['sex'] === 'M' ? false : null), 'sex'];
            $exposures[] = ['f:age15', 'Facteur', 'Âge < 15 ans (vs ≥ 15 ans)', fn($r) => $r['c']['age'] === null ? null : $r['c']['age'] < 15, 'age'];
            $exposures[] = ['f:age50', 'Facteur', 'Âge ≥ 50 ans (vs < 50 ans)', fn($r) => $r['c']['age'] === null ? null : $r['c']['age'] >= 50, 'age'];
            $exposures[] = ['f:hiv', 'Facteur', 'VIH positif (vs négatif)', fn($r) => $r['c']['hiv'] === 'Positif' ? true : ($r['c']['hiv'] === 'Négatif' ? false : null), null];
            $exposures[] = ['f:vac', 'Facteur', 'Vacciné (vs non vacciné)', fn($r) => $r['c']['vaccinated'] === 'yes' ? true : ($r['c']['vaccinated'] === 'no' ? false : null), null];
        }
        $out = []; $skipped = 0; $nOut = 0;
        foreach ($rows as $r) { if (self::outcome($outcome, $r['c']) !== null) { $nOut++; } }
        foreach ($exposures as [$id, $group, $label, $fx, $selfStrat]) {
            $a = $b = $c = $d = 0; $st = [];
            foreach ($rows as $r) {
                $ev = self::outcome($outcome, $r['c']); $ex = $fx($r);
                if ($ev === null || $ex === null) { continue; }
                if ($ex) { $ev ? $a++ : $b++; } else { $ev ? $c++ : $d++; }
                if ($adjust !== 'none' && $selfStrat !== $adjust) {
                    $sv = $adjust === 'sex' ? ($r['c']['sex'] === 'U' ? null : $r['c']['sex']) : $r['c']['age_group'];
                    if ($sv !== null && $sv !== '') { $st[$sv] ??= [0, 0, 0, 0]; $st[$sv][$ex ? ($ev ? 0 : 1) : ($ev ? 2 : 3)]++; }
                }
            }
            $t = StatsService::table($a, $b, $c, $d);
            if (!$t['evaluable']) { $skipped++; continue; }
            $t += ['id' => $id, 'group' => $group, 'label' => $label, 'adj' => null, 'adj_note' => null];
            if ($adjust !== 'none') {
                if ($selfStrat === $adjust) { $t['adj_note'] = 'non applicable (facteur = variable d\'ajustement)'; }
                else { $mh = StatsService::mantelHaenszel(array_values($st)); $t['adj'] = $mh; if (!$mh) { $t['adj_note'] = 'non calculable'; } }
            }
            $out[] = $t;
        }
        $q = StatsService::bh(array_map(fn($t) => $t['p'], $out));
        foreach ($out as $i => &$t) {
            $t['q'] = $q[$i]; $t['significant'] = $t['p'] < StatsService::ALPHA; $t['ci_excludes_1'] = $t['or_lo'] > 1 || $t['or_hi'] < 1;
            $t['low'] = $t['min_expected'] < 5 || $t['events'] < 10;                       // peu d'événements : estimation fragile
            $t['reading'] = StatsService::reading($t['label'], self::OUTCOMES[$outcome][1], $t);
        }
        unset($t);
        usort($out, fn($x, $y) => $x['p'] <=> $y['p'] ?: abs(log($y['or'])) <=> abs(log($x['or'])) ?: strcmp($x['label'], $y['label']));
        return [
            'outcome' => $outcome, 'outcome_label' => self::OUTCOMES[$outcome][0], 'adjust' => $adjust, 'family' => $family,
            'n_outcome' => $nOut, 'rows' => $out, 'skipped' => $skipped,
            'n_tests' => count($out), 'n_sig' => count(array_filter($out, fn($t) => $t['significant'])),
            'n_sig_fdr' => count(array_filter($out, fn($t) => $t['q'] !== null && $t['q'] < StatsService::ALPHA)),
        ];
    }

    /** CSV agrégé (séparateur « ; », UTF-8 avec BOM). */
    public static function csv(array $res, array $filters, string $user): string {
        $h = fopen('php://temp', 'w+'); fwrite($h, "\xEF\xBB\xBF");
        $w = fn(array $r) => fputcsv($h, $r, ';');
        fwrite($h, "# AVERTISSEMENT : associations brutes, exploratoires et non causales ; signe non mentionné = inconnu. Aucune donnée nominative.\n");
        fwrite($h, '# Issue : ' . $res['outcome_label'] . ' ; ajustement : ' . self::ADJUST[$res['adjust']] . ' ; généré le ' . date('c') . ' par ' . preg_replace('/[\r\n]+/', ' ', $user) . "\n");
        fwrite($h, '# Filtres : ' . ($filters ? json_encode($filters, JSON_UNESCAPED_UNICODE) : 'aucun') . "\n");
        $w(['Exposition', 'Groupe', 'a (exposés avec événement)', 'b (exposés sans)', 'c (non exposés avec événement)', 'd (non exposés sans)', 'Risque exposés %', 'Risque non exposés %',
            'RR', 'RR IC95 bas', 'RR IC95 haut', 'OR', 'OR IC95 bas', 'OR IC95 haut', 'p', 'Test', 'q (Benjamini-Hochberg)', 'OR ajusté MH', 'OR aj. IC bas', 'OR aj. IC haut', 'p ajustée', 'Cellule nulle corrigée']);
        $f = fn($x, $d = 3) => $x === null ? '' : str_replace('.', ',', (string) round((float) $x, $d));
        foreach ($res['rows'] as $t) {
            $w([$t['label'], $t['group'], $t['a'], $t['b'], $t['c'], $t['d'], $f($t['risk_exposed'] * 100, 1), $f($t['risk_unexposed'] * 100, 1), $f($t['rr']), $f($t['rr_lo']), $f($t['rr_hi']),
                $f($t['or']), $f($t['or_lo']), $f($t['or_hi']), $f($t['p'], 5), $t['test'], $f($t['q'], 5),
                $f($t['adj']['or'] ?? null), $f($t['adj']['lo'] ?? null), $f($t['adj']['hi'] ?? null), $f($t['adj']['p'] ?? null, 5), $t['corrected'] ? 'oui' : 'non']);
        }
        rewind($h); return (string) stream_get_contents($h);
    }
}
