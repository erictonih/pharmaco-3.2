<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Modèle de classification exploratoire : régression logistique pénalisée (L2, intercept non pénalisé) pour estimer la probabilité
 * d'hospitalisation, de décès ou de confirmation biologique à partir de l'âge, du sexe, du VIH, de la vaccination et des signes cliniques les plus fréquents.
 * Évaluation HONNÊTE : validation croisée stratifiée répétée, prédictions « hors échantillon » uniquement (AUC + IC de Hanley-McNeil, Brier vs prévalence,
 * calibration, seuil de Youden, importance par permutation). Outil de surveillance — jamais un outil diagnostique ; aucune donnée individuelle en sortie.
 */
final class ClassifierService
{
    public const LAMBDA = 1.0;        // pénalité : Σ perte + (λ/2)‖w‖²  (≡ C = 1 de scikit-learn)
    public const FOLDS = 5;
    public const REPEATS = 3;
    public const SEED = 20260;
    public const MAX_ROWS = 6000;
    public const TOP_SYMPTOMS = 5;
    public const MIN_EVENTS = 30;     // en dessous : aucun modèle
    private const AGE = ['<1 an', '1-4 ans', '5-14 ans', '50+ ans'];   // référence : 15-49 ans

    // ── utilitaires ──────────────────────────────────────────────────────────
    private static function shuffle(array $a, int $seed): array {
        mt_srand($seed); for ($i = count($a) - 1; $i > 0; $i--) { $j = mt_rand(0, $i); [$a[$i], $a[$j]] = [$a[$j], $a[$i]]; } return $a;
    }
    public static function sigmoid(float $z): float { return $z >= 0 ? 1 / (1 + exp(-$z)) : exp($z) / (1 + exp($z)); }

    /** AUC de Mann-Whitney (rangs moyens pour les ex æquo). */
    public static function auc(array $p, array $y): ?float {
        $n = count($p); $np = array_sum($y); $nn = $n - $np; if ($np === 0 || $nn === 0) { return null; }
        $idx = range(0, $n - 1); usort($idx, fn($a, $b) => $p[$a] <=> $p[$b]);
        $sum = 0.0; $i = 0;
        while ($i < $n) { $j = $i; while ($j + 1 < $n && $p[$idx[$j + 1]] == $p[$idx[$i]]) { $j++; } $r = ($i + $j) / 2 + 1; for ($k = $i; $k <= $j; $k++) { if ($y[$idx[$k]] === 1) { $sum += $r; } } $i = $j + 1; }
        return ($sum - $np * ($np + 1) / 2) / ($np * $nn);
    }
    /** Courbe ROC (points distincts, ex æquo groupés) ; échantillonnée à $max points pour l'affichage. @return list<array{0:float,1:float}> [FPR, TPR] */
    public static function roc(array $p, array $y, int $max = 80): array {
        $n = count($p); $np = array_sum($y); $nn = $n - $np; if ($np === 0 || $nn === 0) { return []; }
        $idx = range(0, $n - 1); usort($idx, fn($a, $b) => $p[$b] <=> $p[$a]); $tp = $fp = 0; $pts = [[0.0, 0.0]]; $i = 0;
        while ($i < $n) { $j = $i; while ($j < $n && $p[$idx[$j]] == $p[$idx[$i]]) { $y[$idx[$j]] ? $tp++ : $fp++; $j++; } $pts[] = [$fp / $nn, $tp / $np]; $i = $j; }
        if (count($pts) <= $max) { return $pts; }
        $o = []; $step = (count($pts) - 1) / ($max - 1); for ($k = 0; $k < $max; $k++) { $o[] = $pts[(int) round($k * $step)]; } return $o;
    }
    /** IC95 % de Hanley-McNeil. */
    public static function aucCI(float $a, int $np, int $nn): array {
        $q1 = $a / (2 - $a); $q2 = 2 * $a * $a / (1 + $a);
        $v = ($a * (1 - $a) + ($np - 1) * ($q1 - $a * $a) + ($nn - 1) * ($q2 - $a * $a)) / ($np * $nn); $se = sqrt(max(0.0, $v));
        return ['se' => $se, 'lo' => max(0.0, $a - 1.96 * $se), 'hi' => min(1.0, $a + 1.96 * $se)];
    }

    // ── ajustement ───────────────────────────────────────────────────────────
    /**
     * Newton-Raphson pénalisé sur colonnes standardisées. $X : lignes de p valeurs (déjà standardisées).
     * @return array{b0:float,w:list<float>,cov:?array,iters:int,ok:bool}
     */
    public static function fit(array $X, array $y, float $lambda = self::LAMBDA, bool $withCov = false): array {
        $n = count($X); $p = $n ? count($X[0]) : 0; $b0 = 0.0; $w = array_fill(0, $p, 0.0); $ok = false; $it = 0;
        $m = $p + 1; $H = [];
        for ($it = 1; $it <= 30; $it++) {
            $g = array_fill(0, $m, 0.0); $H = array_fill(0, $m, array_fill(0, $m, 0.0));
            foreach ($X as $i => $x) {
                $z = $b0; foreach ($x as $j => $v) { $z += $w[$j] * $v; }
                $pr = self::sigmoid($z); $r = $y[$i] - $pr; $s = max($pr * (1 - $pr), 1e-9);
                $g[0] += $r; $H[0][0] += $s;
                foreach ($x as $j => $v) { if ($v == 0.0) { continue; } $g[$j + 1] += $r * $v; $H[0][$j + 1] += $s * $v;
                    foreach ($x as $k => $u) { if ($k < $j || $u == 0.0) { continue; } $H[$j + 1][$k + 1] += $s * $v * $u; } }
            }
            for ($j = 0; $j < $p; $j++) { $g[$j + 1] -= $lambda * $w[$j]; $H[$j + 1][$j + 1] += $lambda; }
            for ($a = 0; $a < $m; $a++) { for ($c = 0; $c < $a; $c++) { $H[$a][$c] = $H[$c][$a]; } }
            $d = self::solve($H, $g); if ($d === null) { break; }
            $b0 += $d[0]; $mx = abs($d[0]); for ($j = 0; $j < $p; $j++) { $w[$j] += $d[$j + 1]; $mx = max($mx, abs($d[$j + 1])); }
            if ($mx < 1e-9) { $ok = true; break; }
        }
        return ['b0' => $b0, 'w' => $w, 'cov' => $withCov ? self::inv($H) : null, 'iters' => $it, 'ok' => $ok];
    }
    private static function solve(array $A, array $b): ?array {
        $n = count($b); for ($i = 0; $i < $n; $i++) { $A[$i][] = $b[$i]; }
        for ($c = 0; $c < $n; $c++) {
            $pv = $c; for ($r = $c + 1; $r < $n; $r++) { if (abs($A[$r][$c]) > abs($A[$pv][$c])) { $pv = $r; } }
            if (abs($A[$pv][$c]) < 1e-12) { return null; }
            [$A[$c], $A[$pv]] = [$A[$pv], $A[$c]];
            for ($r = $c + 1; $r < $n; $r++) { $f = $A[$r][$c] / $A[$c][$c]; if ($f != 0.0) { for ($k = $c; $k <= $n; $k++) { $A[$r][$k] -= $f * $A[$c][$k]; } } }
        }
        $x = array_fill(0, $n, 0.0);
        for ($i = $n - 1; $i >= 0; $i--) { $s = $A[$i][$n]; for ($k = $i + 1; $k < $n; $k++) { $s -= $A[$i][$k] * $x[$k]; } $x[$i] = $s / $A[$i][$i]; }
        return $x;
    }
    private static function inv(array $A): ?array {
        $n = count($A); $out = [];
        for ($j = 0; $j < $n; $j++) { $e = array_fill(0, $n, 0.0); $e[$j] = 1.0; $c = self::solve($A, $e); if ($c === null) { return null; } $out[] = $c; }
        return $out;   // symétrique : colonnes = lignes
    }
    private static function predict(array $X, array $m): array { $o = []; foreach ($X as $x) { $z = $m['b0']; foreach ($x as $j => $v) { $z += $m['w'][$j] * $v; } $o[] = self::sigmoid($z); } return $o; }
    /** @return array{0:list<float>,1:list<float>} moyennes et écarts-types (population) par colonne */
    private static function scaler(array $X): array {
        $n = count($X); $p = count($X[0]); $mu = $sd = [];
        for ($j = 0; $j < $p; $j++) { $s = 0.0; foreach ($X as $x) { $s += $x[$j]; } $m = $s / $n; $v = 0.0; foreach ($X as $x) { $v += ($x[$j] - $m) ** 2; } $d = sqrt($v / $n); $mu[] = $m; $sd[] = $d < 1e-9 ? 1.0 : $d; }
        return [$mu, $sd];
    }
    private static function scale(array $X, array $mu, array $sd): array { return array_map(fn($x) => array_map(fn($v, $j) => ($v - $mu[$j]) / $sd[$j], $x, array_keys($x)), $X); }

    // ── construction de la matrice ──────────────────────────────────────────
    /** @return array{names:list<string>,labels:list<string>,X:list<list<float>>,y:list<int>,age_cols:list<int>} */
    public static function design(array $rows, array $symptoms, string $outcome): array {
        $freq = [];
        foreach ($rows as $r) { if ($r['desc']) { foreach ($r['pres'] as $id => $_) { if (isset($symptoms[$id])) { $freq[$id] = ($freq[$id] ?? 0) + 1; } } } }
        arsort($freq); $top = array_slice(array_keys($freq), 0, self::TOP_SYMPTOMS);      // choisis sans regarder l'issue
        $names = []; $labels = [];
        foreach (self::AGE as $a) { $names[] = 'age:' . $a; $labels[] = 'Âge ' . $a . ' (vs 15-49 ans)'; }
        $names[] = 'age:na'; $labels[] = 'Âge non renseigné (vs 15-49 ans)';
        $names[] = 'sexF'; $labels[] = 'Sexe féminin (vs masculin / inconnu)';
        $names[] = 'hivPos'; $labels[] = 'VIH positif (vs négatif)'; $names[] = 'hivNA'; $labels[] = 'VIH non renseigné (vs négatif)';
        $names[] = 'vacYes'; $labels[] = 'Vacciné (vs non vacciné)'; $names[] = 'vacNA'; $labels[] = 'Vaccination non renseignée (vs non vacciné)';
        $names[] = 'desc'; $labels[] = 'Description clinique disponible';
        foreach ($top as $id) { $names[] = 'sign:' . $id; $labels[] = $symptoms[$id] . ' (mentionné)'; }
        $X = []; $y = [];
        foreach ($rows as $r) {
            $c = $r['c']; $ev = AssociationService::outcome($outcome, $c); if ($ev === null) { continue; }
            $x = []; foreach (self::AGE as $a) { $x[] = $c['age_group'] === $a ? 1.0 : 0.0; }
            $x[] = $c['age'] === null ? 1.0 : 0.0; $x[] = $c['sex'] === 'F' ? 1.0 : 0.0;
            $x[] = $c['hiv'] === 'Positif' ? 1.0 : 0.0; $x[] = $c['hiv'] === 'Non renseigné' ? 1.0 : 0.0;
            $x[] = $c['vaccinated'] === 'yes' ? 1.0 : 0.0; $x[] = $c['vaccinated'] === 'unknown' ? 1.0 : 0.0; $x[] = $r['desc'] ? 1.0 : 0.0;
            foreach ($top as $id) { $x[] = ($r['desc'] && isset($r['pres'][$id])) ? 1.0 : 0.0; }
            $X[] = $x; $y[] = $ev ? 1 : 0;
        }
        return ['names' => $names, 'labels' => $labels, 'X' => $X, 'y' => $y, 'age_cols' => [0, 1, 2, 3, 4]];
    }

    // ── validation croisée ──────────────────────────────────────────────────
    private static function folds(array $y, int $repeat): array {
        $pos = $neg = []; foreach ($y as $i => $v) { $v ? $pos[] = $i : $neg[] = $i; }
        $f = array_fill(0, count($y), 0);
        foreach ([[$pos, 1], [$neg, 2]] as [$ids, $salt]) { $ids = self::shuffle($ids, self::SEED + $repeat * 97 + $salt); foreach ($ids as $k => $i) { $f[$i] = $k % self::FOLDS; } }
        return $f;
    }
    /** Prédictions hors échantillon d'une répétition. Retourne [pred, modèles par pli, plis]. */
    private static function oof(array $X, array $y, array $cols, int $repeat): array {
        $f = self::folds($y, $repeat); $n = count($y); $pred = array_fill(0, $n, 0.0); $models = [];
        for ($k = 0; $k < self::FOLDS; $k++) {
            $tr = $te = []; for ($i = 0; $i < $n; $i++) { if ($f[$i] === $k) { $te[] = $i; } else { $tr[] = $i; } }
            $sub = fn(array $ids) => array_map(fn($i) => array_map(fn($j) => $X[$i][$j], $cols), $ids);
            $Xtr = $sub($tr); [$mu, $sd] = self::scaler($Xtr);
            $m = self::fit(self::scale($Xtr, $mu, $sd), array_map(fn($i) => $y[$i], $tr)); $m['mu'] = $mu; $m['sd'] = $sd; $models[$k] = $m;
            $p = self::predict(self::scale($sub($te), $mu, $sd), $m); foreach ($te as $q => $i) { $pred[$i] = $p[$q]; }
        }
        return [$pred, $models, $f];
    }

    /**
     * @param array $rows lignes de SymptomAnalytics::statRows() ; $symptoms : id => libellé (déjà filtrés selon les droits)
     */
    public static function run(array $rows, array $symptoms, string $outcome = 'hosp', bool $debug = false, int $minEvents = self::MIN_EVENTS): array {
        $outcome = isset(AssociationService::OUTCOMES[$outcome]) ? $outcome : 'hosp';
        $d = self::design($rows, $symptoms, $outcome); $X = $d['X']; $y = $d['y']; $n = count($y);
        $res = ['ok' => false, 'outcome' => $outcome, 'outcome_label' => AssociationService::OUTCOMES[$outcome][0], 'n' => $n, 'events' => array_sum($y), 'warnings' => [], 'p' => count($d['names'])];
        $res['non_events'] = $n - $res['events'];
        if ($res['events'] < $minEvents || $res['non_events'] < $minEvents) {
            $res['warnings'][] = 'Modèle non ajusté : au moins ' . $minEvents . ' dossiers avec et sans l\'issue sont nécessaires (ici ' . $res['events'] . ' / ' . $res['non_events'] . ').'; return $res;
        }
        if ($n > self::MAX_ROWS) {
            $keep = array_slice(self::shuffle(range(0, $n - 1), self::SEED), 0, self::MAX_ROWS); sort($keep);
            $X = array_map(fn($i) => $X[$i], $keep); $y = array_map(fn($i) => $y[$i], $keep);
            $res['warnings'][] = 'Échantillon aléatoire de ' . self::MAX_ROWS . ' dossiers (sur ' . $n . ') utilisé pour limiter le temps de calcul.'; $n = self::MAX_ROWS;
            $res['events'] = array_sum($y); $res['non_events'] = $n - $res['events'];
        }
        $p = count($d['names']); $all = range(0, $p - 1); $nE = $res['events']; $nN = $res['non_events'];
        if ($nE / $p < 10) { $res['warnings'][] = 'Peu d\'événements par variable (' . round($nE / $p, 1) . ' < 10) : le modèle est instable ; lire les résultats avec une grande prudence.'; }
        // CV répétée, modèle complet
        $preds = []; $aucs = []; $first = null;
        for ($r = 0; $r < self::REPEATS; $r++) { [$pr, $models, $f] = self::oof($X, $y, $all, $r); $preds[] = $pr; $aucs[] = self::auc($pr, $y); if ($r === 0) { $first = [$pr, $models, $f]; } }
        $pm = array_fill(0, $n, 0.0); foreach ($preds as $pr) { foreach ($pr as $i => $v) { $pm[$i] += $v / self::REPEATS; } }
        $auc = self::auc($pm, $y); $ci = self::aucCI($auc, $nE, $nN);
        // Brier vs prévalence
        $prev = $nE / $n; $br = $b0 = 0.0; foreach ($pm as $i => $v) { $br += ($v - $y[$i]) ** 2; $b0 += ($prev - $y[$i]) ** 2; } $br /= $n; $b0 /= $n;
        // calibration par déciles
        $idx = range(0, $n - 1); usort($idx, fn($a, $b) => $pm[$a] <=> $pm[$b]); $cal = [];
        for ($q = 0; $q < 10; $q++) { $s = (int) floor($q * $n / 10); $e = (int) floor(($q + 1) * $n / 10); $m = $o = 0.0; $c = 0; for ($k = $s; $k < $e; $k++) { $m += $pm[$idx[$k]]; $o += $y[$idx[$k]]; $c++; } if ($c) { $cal[] = ['n' => $c, 'pred' => $m / $c, 'obs' => $o / $c]; } }
        // seuil de Youden
        $cand = array_unique(array_map(fn($v) => round($v, 6), $pm)); sort($cand); $bestJ = -2; $thr = 0.5; $cm = null;
        foreach ($cand as $t) { $tp = $fp = $tn = $fn = 0; foreach ($pm as $i => $v) { $pos = $v >= $t; if ($y[$i]) { $pos ? $tp++ : $fn++; } else { $pos ? $fp++ : $tn++; } }
            $j = $tp / max(1, $tp + $fn) + $tn / max(1, $tn + $fp) - 1; if ($j > $bestJ + 1e-12) { $bestJ = $j; $thr = $t; $cm = [$tp, $fp, $tn, $fn]; } }
        [$tp, $fp, $tn, $fn] = $cm;
        // modèle « âge seul »
        $ageP = []; for ($r = 0; $r < self::REPEATS; $r++) { $ageP[] = self::auc(self::oof($X, $y, $d['age_cols'], $r)[0], $y); }
        // importance par permutation (répétition 1, 3 permutations) : baisse d'AUC hors échantillon
        $imp = []; [$pr0, $models0, $f0] = $first;
        for ($j = 0; $j < $p; $j++) {
            $drop = 0.0; $cnt = 0;
            for ($q = 0; $q < 3; $q++) {
                $pp = array_fill(0, $n, 0.0);
                for ($k = 0; $k < self::FOLDS; $k++) {
                    $te = []; foreach ($f0 as $i => $fk) { if ($fk === $k) { $te[] = $i; } }
                    $col = array_map(fn($i) => $X[$i][$j], $te); $col = self::shuffle($col, self::SEED + 1000 + $j * 31 + $q * 7 + $k);
                    $m = $models0[$k]; $Xte = []; foreach ($te as $t => $i) { $x = $X[$i]; $x[$j] = $col[$t]; $Xte[] = $x; }
                    $pk = self::predict(self::scale($Xte, $m['mu'], $m['sd']), $m); foreach ($te as $t => $i) { $pp[$i] = $pk[$t]; }
                }
                $drop += self::auc($pr0, $y) - self::auc($pp, $y); $cnt++;
            }
            $imp[] = ['name' => $d['names'][$j], 'label' => $d['labels'][$j], 'drop' => $drop / $cnt];
        }
        usort($imp, fn($a, $b) => $b['drop'] <=> $a['drop']);
        // modèle final (toutes les données) : coefficients ramenés à l'échelle d'origine, OR + IC (Wald, approximatif car pénalisé)
        [$mu, $sd] = self::scaler($X); $fin = self::fit(self::scale($X, $mu, $sd), $y, self::LAMBDA, true); $coef = []; $b0o = $fin['b0'];
        for ($j = 0; $j < $p; $j++) {
            $b = $fin['w'][$j] / $sd[$j]; $b0o -= $b * $mu[$j]; $se = $fin['cov'] ? sqrt(max(0.0, $fin['cov'][$j + 1][$j + 1])) / $sd[$j] : null;
            $coef[] = ['name' => $d['names'][$j], 'label' => $d['labels'][$j], 'beta' => $b, 'or' => exp($b), 'lo' => $se !== null ? exp($b - 1.96 * $se) : null, 'hi' => $se !== null ? exp($b + 1.96 * $se) : null,
                       'prev' => array_sum(array_column($X, $j)) / $n];
        }
        $useful = $ci['lo'] > 0.5;
        if (!$useful) { $res['warnings'][] = 'L\'IC95 % de l\'AUC inclut 0,5 : le modèle ne discrimine pas mieux que le hasard de façon démontrable ; le calculateur de scénario est masqué.'; }
        if (!$fin['ok']) { $res['warnings'][] = 'L\'ajustement n\'a pas totalement convergé.'; }
        $res = array_replace($res, ['ok' => true, 'auc' => $auc, 'auc_ci' => $ci, 'auc_repeats' => $aucs, 'auc_age' => array_sum($ageP) / count($ageP), 'prevalence' => $prev, 'brier' => $br, 'brier_ref' => $b0,
            'brier_skill' => $b0 > 0 ? 1 - $br / $b0 : null, 'calibration' => $cal, 'roc' => self::roc($pm, $y), 'importance' => $imp, 'coef' => $coef, 'intercept' => $b0o, 'useful' => $useful,
            'threshold' => ['t' => $thr, 'sens' => $tp / max(1, $tp + $fn), 'spec' => $tn / max(1, $tn + $fp), 'ppv' => $tp + $fp ? $tp / ($tp + $fp) : null, 'npv' => $tn + $fn ? $tn / ($tn + $fn) : null, 'tp' => $tp, 'fp' => $fp, 'tn' => $tn, 'fn' => $fn],
            'folds' => self::FOLDS, 'repeats' => self::REPEATS, 'lambda' => self::LAMBDA]);
        if ($debug) { $res['dbg'] = ['X' => $X, 'y' => $y, 'names' => $d['names'], 'folds0' => $f0, 'oof0' => $pr0, 'oof_mean' => $pm, 'z' => ['b0' => $fin['b0'], 'w' => $fin['w'], 'mu' => $mu, 'sd' => $sd]]; }
        return $res;
    }

    public static function csv(array $res, array $filters, string $user): string {
        $o = fopen('php://temp', 'r+'); fwrite($o, "\xEF\xBB\xBF");
        fwrite($o, '# Modèle logistique exploratoire (non diagnostique) — issue : ' . ($res['outcome_label'] ?? '') . ' ; généré par ' . $user . ' le ' . date('Y-m-d H:i') . "\n");
        foreach ($filters as $k => $v) { fwrite($o, '# ' . $k . ' : ' . $v . "\n"); }
        if (!empty($res['ok'])) { fwrite($o, '# AUC hors échantillon = ' . round($res['auc'], 3) . ' [' . round($res['auc_ci']['lo'], 3) . ' ; ' . round($res['auc_ci']['hi'], 3) . "]\n"); }
        fputcsv($o, ['variable', 'OR', 'IC95_bas', 'IC95_haut', 'prevalence_dans_les_donnees', 'baisse_AUC_permutation'], ';');
        $imp = []; foreach ($res['importance'] ?? [] as $i) { $imp[$i['name']] = $i['drop']; }
        foreach ($res['coef'] ?? [] as $c) { fputcsv($o, [$c['label'], round($c['or'], 3), $c['lo'] !== null ? round($c['lo'], 3) : '', $c['hi'] !== null ? round($c['hi'], 3) : '', round($c['prev'], 4), round($imp[$c['name']] ?? 0, 4)], ';'); }
        rewind($o); return (string) stream_get_contents($o);
    }
}
