<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Régression linéaire (moindres carrés ordinaires) avec inférence complète : erreurs-types, t, p, IC95 % (loi t), R², R² ajusté, F, Durbin-Watson, VIF, résidus studentisés (Q-Q).
 * Deux usages exploratoires : (1) tendance linéaire du nombre de cas par semaine ; (2) régression multiple du délai début des signes → notification.
 * Agrégats uniquement ; association ≠ causalité ; les hypothèses (linéarité, variance constante, normalité des résidus) se jugent sur les graphiques de diagnostic.
 */
final class LinearModelService
{
    public const MIN_DELAY_N = 40;
    public const MAX_DELAY = 120;

    /** Inverse de Gauss-Jordan ; null si singulière. */
    public static function inverse(array $A): ?array {
        $n = count($A); for ($i = 0; $i < $n; $i++) { for ($j = 0; $j < $n; $j++) { $A[$i][] = $i === $j ? 1.0 : 0.0; } }
        for ($c = 0; $c < $n; $c++) {
            $pv = $c; for ($r = $c + 1; $r < $n; $r++) { if (abs($A[$r][$c]) > abs($A[$pv][$c])) { $pv = $r; } }
            if (abs($A[$pv][$c]) < 1e-11) { return null; }
            [$A[$c], $A[$pv]] = [$A[$pv], $A[$c]]; $d = $A[$c][$c]; for ($k = 0; $k < 2 * $n; $k++) { $A[$c][$k] /= $d; }
            for ($r = 0; $r < $n; $r++) { if ($r !== $c && $A[$r][$c] != 0.0) { $f = $A[$r][$c]; for ($k = 0; $k < 2 * $n; $k++) { $A[$r][$k] -= $f * $A[$c][$k]; } } }
        }
        return array_map(fn($row) => array_slice($row, $n), $A);
    }

    /**
     * @param list<list<float>> $X prédicteurs (sans constante) ; @param list<float> $y ; @param list<string> $names noms des prédicteurs
     * @return array<string,mixed>|null null si le système est singulier ou trop petit
     */
    public static function ols(array $X, array $y, array $names): ?array {
        $n = count($y); $p = $n ? count($X[0]) : 0; $k = $p + 1; $df = $n - $k;
        if ($df < 2) { return null; }
        $A = array_fill(0, $k, array_fill(0, $k, 0.0)); $b = array_fill(0, $k, 0.0);
        foreach ($X as $i => $x) { $z = array_merge([1.0], $x); for ($a = 0; $a < $k; $a++) { $b[$a] += $z[$a] * $y[$i]; for ($c = $a; $c < $k; $c++) { $A[$a][$c] += $z[$a] * $z[$c]; } } }
        for ($a = 0; $a < $k; $a++) { for ($c = 0; $c < $a; $c++) { $A[$a][$c] = $A[$c][$a]; } }
        $V = self::inverse($A); if ($V === null) { return null; }
        $beta = []; for ($a = 0; $a < $k; $a++) { $s = 0.0; for ($c = 0; $c < $k; $c++) { $s += $V[$a][$c] * $b[$c]; } $beta[] = $s; }
        $fit = $res = []; $sse = 0.0; $mean = array_sum($y) / $n; $sst = 0.0; $hat = [];
        foreach ($X as $i => $x) {
            $z = array_merge([1.0], $x); $f = 0.0; for ($a = 0; $a < $k; $a++) { $f += $beta[$a] * $z[$a]; }
            $fit[] = $f; $e = $y[$i] - $f; $res[] = $e; $sse += $e * $e; $sst += ($y[$i] - $mean) ** 2;
            $h = 0.0; for ($a = 0; $a < $k; $a++) { $t = 0.0; for ($c = 0; $c < $k; $c++) { $t += $V[$a][$c] * $z[$c]; } $h += $z[$a] * $t; } $hat[] = $h;
        }
        $s2 = $sse / $df; $tq = MathStats::tQuantile(0.975, (float) $df); $coef = [];
        foreach ($beta as $a => $bv) {
            $se = sqrt(max(0.0, $s2 * $V[$a][$a])); $t = $se > 0 ? $bv / $se : 0.0;
            $coef[] = ['name' => $a === 0 ? '(constante)' : $names[$a - 1], 'beta' => $bv, 'se' => $se, 't' => $t, 'p' => MathStats::tTwoSided($t, (float) $df), 'lo' => $bv - $tq * $se, 'hi' => $bv + $tq * $se];
        }
        $ssr = $sst - $sse; $r2 = $sst > 0 ? 1 - $sse / $sst : 0.0; $F = $p > 0 && $sse > 0 ? ($ssr / $p) / ($sse / $df) : null;
        $dwn = 0.0; for ($i = 1; $i < $n; $i++) { $dwn += ($res[$i] - $res[$i - 1]) ** 2; }
        // résidus studentisés internes et quantiles théoriques (Q-Q)
        $s = sqrt($s2); $st = []; foreach ($res as $i => $e) { $den = $s * sqrt(max(1e-12, 1 - $hat[$i])); $st[] = $e / $den; }
        $ord = $st; sort($ord); $qq = []; foreach ($ord as $i => $v) { $qq[] = ['q' => MathStats::normQuantile(($i + 1 - 0.375) / ($n + 0.25)), 'r' => $v]; }
        return ['n' => $n, 'k' => $k, 'df' => $df, 'coef' => $coef, 'r2' => $r2, 'r2_adj' => 1 - (1 - $r2) * ($n - 1) / $df, 'rmse' => sqrt($s2), 'sse' => $sse, 'sst' => $sst,
                'F' => $F, 'F_p' => $F !== null ? MathStats::fSurvival($F, (float) $p, (float) $df) : null, 'dw' => $sse > 0 ? $dwn / $sse : null,
                'fitted' => $fit, 'resid' => $res, 'stud' => $st, 'qq' => $qq, 'vif' => $p > 1 ? self::vif($X) : [], 'V' => $V, 'tq' => $tq, 's2' => $s2, 'beta' => $beta];
    }

    /** VIF de chaque prédicteur (diagonale de l'inverse de la matrice de corrélation). */
    public static function vif(array $X): array {
        $n = count($X); $p = count($X[0]); $mu = $sd = [];
        for ($j = 0; $j < $p; $j++) { $m = array_sum(array_column($X, $j)) / $n; $v = 0.0; foreach ($X as $x) { $v += ($x[$j] - $m) ** 2; } $mu[] = $m; $sd[] = sqrt($v); }
        $R = array_fill(0, $p, array_fill(0, $p, 0.0));
        for ($a = 0; $a < $p; $a++) { for ($c = $a; $c < $p; $c++) {
            if ($sd[$a] < 1e-12 || $sd[$c] < 1e-12) { $r = $a === $c ? 1.0 : 0.0; } else { $s = 0.0; foreach ($X as $x) { $s += ($x[$a] - $mu[$a]) * ($x[$c] - $mu[$c]); } $r = $s / ($sd[$a] * $sd[$c]); }
            $R[$a][$c] = $R[$c][$a] = $r; } }
        $Ri = self::inverse($R); if ($Ri === null) { return array_fill(0, $p, null); }
        return array_map(fn($i) => $Ri[$i][$i], range(0, $p - 1));
    }

    /**
     * Tendance linéaire du nombre de cas par semaine sur les $lastN dernières semaines (0 = toutes) + prolongement sur $h semaines.
     * Bande de confiance (moyenne) et de prédiction (nouvelle semaine) à 95 %.
     * @param list<string> $labels @param list<float> $obs
     */
    public static function trend(array $labels, array $obs, int $lastN = 26, int $h = 4): array {
        $n0 = count($obs); $m = $lastN > 0 ? min($lastN, $n0) : $n0;
        if ($m < 8) { return ['ok' => false, 'warnings' => ['Au moins 8 semaines sont nécessaires pour une régression de tendance (' . $m . ' disponibles).']]; }
        $y = array_map('floatval', array_slice($obs, -$m)); $lab = array_slice($labels, -$m);
        $X = []; for ($t = 0; $t < $m; $t++) { $X[] = [(float) $t]; }
        $fit = self::ols($X, $y, ['semaine (par semaine écoulée)']); if ($fit === null) { return ['ok' => false, 'warnings' => ['Régression impossible (série constante ?).']]; }
        $tbar = ($m - 1) / 2; $sxx = 0.0; for ($t = 0; $t < $m; $t++) { $sxx += ($t - $tbar) ** 2; }
        $line = []; $a = $fit['beta'][0]; $b = $fit['beta'][1]; $s = sqrt($fit['s2']); $tq = $fit['tq'];
        $d = null; [$yy, $ww] = array_map('intval', explode('-W', (string) end($lab))); $d = (new \DateTimeImmutable())->setISODate($yy, $ww);
        for ($t = 0; $t < $m + $h; $t++) {
            $fut = $t >= $m; if ($fut) { $d = $d->modify('+1 week'); }
            $mu = $a + $b * $t; $seMean = $s * sqrt(1 / $m + ($t - $tbar) ** 2 / $sxx); $sePred = sqrt($s * $s + $seMean * $seMean);
            $line[] = ['label' => $fut ? $d->format('o') . '-W' . $d->format('W') : $lab[$t], 't' => $t, 'fit' => $mu, 'ci_lo' => $mu - $tq * $seMean, 'ci_hi' => $mu + $tq * $seMean, 'pi_lo' => $mu - $tq * $sePred, 'pi_hi' => $mu + $tq * $sePred, 'future' => $fut];
        }
        $warn = []; if ($fit['dw'] !== null && ($fit['dw'] < 1.2 || $fit['dw'] > 2.8)) { $warn[] = 'Durbin-Watson = ' . round($fit['dw'], 2) . ' : résidus autocorrélés (fréquent pour une série temporelle) ; les p et IC sont probablement trop optimistes.'; }
        $warn[] = 'Une droite ne peut pas suivre une épidémie qui monte puis redescend : à utiliser sur une fenêtre courte et monotone.';
        return ['ok' => true, 'n' => $m, 'fit' => $fit, 'obs' => $y, 'labels' => $lab, 'line' => $line, 'warnings' => $warn, 'slope' => $b, 'slope_p' => $fit['coef'][1]['p']];
    }

    /** Régression multiple du délai début des signes → notification (jours) ; $log = ln(1 + délai). Observations complètes sur l'âge, la date de début et de notification. */
    public static function delayModel(array $cases, bool $log = false): array {
        $names = ['Âge (par 10 ans)', 'Sexe féminin', 'VIH positif', 'VIH non renseigné', 'Vacciné', 'Vaccination non renseignée', 'Hospitalisé', 'Cas confirmé'];
        $X = []; $y = []; $miss = $neg = $big = $noage = 0;
        foreach ($cases as $c) {
            if (empty($c['onset']) || empty($c['date'])) { $miss++; continue; }
            $d = (int) round((strtotime($c['date']) - strtotime($c['onset'])) / 86400);
            if ($d < 0) { $neg++; continue; } if ($d > self::MAX_DELAY) { $big++; continue; }
            if ($c['age'] === null) { $noage++; continue; }
            $X[] = [$c['age'] / 10, $c['sex'] === 'F' ? 1.0 : 0.0, $c['hiv'] === 'Positif' ? 1.0 : 0.0, $c['hiv'] === 'Non renseigné' ? 1.0 : 0.0, $c['vaccinated'] === 'yes' ? 1.0 : 0.0, $c['vaccinated'] === 'unknown' ? 1.0 : 0.0, $c['hospitalised'] ? 1.0 : 0.0, $c['status'] === 'confirmed' ? 1.0 : 0.0];
            $y[] = $log ? log(1 + $d) : (float) $d;
        }
        $res = ['ok' => false, 'log' => $log, 'n' => count($y), 'excluded' => ['sans date' => $miss, 'délai négatif' => $neg, 'délai > ' . self::MAX_DELAY . ' j' => $big, 'âge manquant' => $noage], 'warnings' => []];
        if (count($y) < self::MIN_DELAY_N) { $res['warnings'][] = 'Moins de ' . self::MIN_DELAY_N . ' dossiers complets (' . count($y) . ') : régression non calculée.'; return $res; }
        // colonnes constantes retirées (sinon matrice singulière)
        $keep = []; foreach ($names as $j => $_) { $col = array_column($X, $j); if (max($col) - min($col) > 0) { $keep[] = $j; } }
        $Xk = array_map(fn($x) => array_map(fn($j) => $x[$j], $keep), $X); $nk = array_map(fn($j) => $names[$j], $keep);
        $fit = $keep ? self::ols($Xk, $y, $nk) : null;
        if ($fit === null) { $res['warnings'][] = 'Régression impossible (colinéarité parfaite ou variables constantes).'; return $res; }
        $res['dropped'] = array_values(array_diff($names, $nk));
        if ($log) { $res['warnings'][] = 'Variable étudiée : ln(1 + délai). exp(coefficient) ≈ rapport multiplicatif du délai (1 + j).'; }
        elseif (self::skew($y) > 1.0) { $res['warnings'][] = 'Le délai est très asymétrique (queue à droite) : les résidus ne seront pas normaux ; essayer la variante logarithmique.'; }
        if ($fit['n'] / count($nk) < 10) { $res['warnings'][] = 'Moins de 10 observations par variable : estimation instable.'; }
        return array_replace($res, ['ok' => true, 'fit' => $fit, 'mean_y' => array_sum($y) / count($y), 'median_y' => self::median($y)]);
    }
    private static function median(array $v): float { sort($v); $n = count($v); return $n % 2 ? (float) $v[intdiv($n, 2)] : ($v[$n / 2 - 1] + $v[$n / 2]) / 2; }
    private static function skew(array $y): float {
        $n = count($y); $m = array_sum($y) / $n; $s2 = $s3 = 0.0; foreach ($y as $v) { $s2 += ($v - $m) ** 2; $s3 += ($v - $m) ** 3; }
        $s = sqrt($s2 / $n); return $s > 0 ? ($s3 / $n) / ($s ** 3) : 0.0;
    }

    public static function csv(array $trend, array $delay, array $filters, string $user): string {
        $o = fopen('php://temp', 'r+'); fwrite($o, "\xEF\xBB\xBF");
        fwrite($o, '# Régressions linéaires exploratoires ; généré par ' . $user . ' le ' . date('Y-m-d H:i') . "\n");
        foreach ($filters as $k => $v) { fwrite($o, '# ' . $k . ' : ' . $v . "\n"); }
        fputcsv($o, ['modele', 'variable', 'coefficient', 'erreur_type', 't', 'p', 'IC95_bas', 'IC95_haut', 'n', 'R2', 'R2_ajuste'], ';');
        foreach ([['tendance hebdomadaire', $trend['fit'] ?? null], ['délai de notification' . (!empty($delay['log']) ? ' (ln)' : ''), $delay['fit'] ?? null]] as [$lab, $fit]) {
            if (!$fit) { continue; }
            foreach ($fit['coef'] as $c) { fputcsv($o, [$lab, $c['name'], round($c['beta'], 5), round($c['se'], 5), round($c['t'], 3), round($c['p'], 6), round($c['lo'], 5), round($c['hi'], 5), $fit['n'], round($fit['r2'], 5), round($fit['r2_adj'], 5)], ';'); }
        }
        rewind($o); return (string) stream_get_contents($o);
    }
}
