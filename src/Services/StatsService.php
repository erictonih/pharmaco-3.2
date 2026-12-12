<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Statistiques d'association sur un tableau 2×2 (exposition × événement) : risques, RR, OR, différence de risque,
 * IC95 %, p-value (khi-deux de Pearson, ou test exact de Fisher si un effectif théorique < 5), OR ajusté de Mantel-Haenszel.
 *
 *            événement   pas d'événement
 *  exposés       a             b
 *  non exposés   c             d
 *
 * Conventions (cf. guides de lecture d'une thèse de médecine) : OR = (a/b)/(c/d) ; RR = (a/(a+b))/(c/(c+d)) ;
 * valeur d'absence d'effet = 1 (OR, RR) ou 0 (différence) ; IC95 % de Woolf (OR) et de Katz (RR), échelle logarithmique ;
 * correction de Haldane-Anscombe (+0,5 à chaque cellule) lorsqu'une cellule est nulle (signalée). Résultats BRUTS, non ajustés,
 * sauf Mantel-Haenszel. Aucune causalité n'est affirmée. Pas de HR : le Sheet ne contient pas de durée de suivi.
 */
final class StatsService
{
    public const Z = 1.959963984540054;
    public const ALPHA = 0.05;

    // ── lois ────────────────────────────────────────────────────────────────
    /** erfc(x) pour x ≥ 0 : série de Taylor (x < 3) ou fraction continue (x ≥ 3) ; précision ≈ 1e-13. */
    public static function erfc(float $x): float {
        if ($x < 0) { return 2 - self::erfc(-$x); }
        if ($x < 3) {
            $sum = $x; $term = $x; $x2 = $x * $x;
            for ($n = 1; $n < 200; $n++) { $term *= -$x2 / $n; $add = $term / (2 * $n + 1); $sum += $add; if (abs($add) < 1e-17 * abs($sum)) { break; } }
            return 1 - 2 / sqrt(M_PI) * $sum;
        }
        $f = 0.0; for ($k = 60; $k >= 1; $k--) { $f = $k / 2 / ($x + $f); }
        return exp(-$x * $x) / sqrt(M_PI) / ($x + $f);
    }
    /** p bilatérale d'un z : 2·(1 − Φ(|z|)). */
    public static function pFromZ(float $z): float { return min(1.0, self::erfc(abs($z) / M_SQRT2)); }
    /** p d'un khi-deux à 1 ddl. */
    public static function pChi2(float $x): float { return $x <= 0 ? 1.0 : min(1.0, self::erfc(sqrt($x / 2))); }

    /** @var float[] */
    private static array $lf = [0.0];
    private static function logFact(int $n): float {
        for ($i = count(self::$lf); $i <= $n; $i++) { self::$lf[$i] = self::$lf[$i - 1] + log($i); }
        return self::$lf[$n];
    }
    /** Test exact de Fisher bilatéral (somme des tables de probabilité ≤ celle observée, comme R fisher.test). */
    public static function fisher(int $a, int $b, int $c, int $d): float {
        $m = $a + $b; $k = $a + $c; $n = $a + $b + $c + $d;
        if ($n === 0) { return 1.0; }
        $lo = max(0, $k - ($n - $m)); $hi = min($m, $k);
        $lp = fn(int $x): float => self::logFact($m) - self::logFact($x) - self::logFact($m - $x) + self::logFact($n - $m) - self::logFact($k - $x) - self::logFact($n - $m - $k + $x) - (self::logFact($n) - self::logFact($k) - self::logFact($n - $k));
        $obs = $lp($a); $p = 0.0;
        for ($x = $lo; $x <= $hi; $x++) { $l = $lp($x); if ($l <= $obs + 1e-7) { $p += exp($l); } }
        return min(1.0, $p);
    }

    /** Test binomial exact bilatéral, hypothèse nulle p = 0,5 (somme des probabilités ≤ celle observée, comme scipy.stats.binomtest). */
    public static function binomHalf(int $k, int $n): float {
        if ($n <= 0) { return 1.0; }
        $lp = fn(int $x): float => self::logFact($n) - self::logFact($x) - self::logFact($n - $x) - $n * log(2);
        $obs = $lp($k); $p = 0.0;
        for ($x = 0; $x <= $n; $x++) { $l = $lp($x); if ($l <= $obs + 1e-7) { $p += exp($l); } }
        return min(1.0, $p);
    }

    // ── tableau 2×2 ─────────────────────────────────────────────────────────
    /** @return array<string,mixed> */
    public static function table(int $a, int $b, int $c, int $d): array {
        $n1 = $a + $b; $n0 = $c + $d; $e1 = $a + $c; $e0 = $b + $d; $n = $n1 + $n0;
        $r = ['a' => $a, 'b' => $b, 'c' => $c, 'd' => $d, 'n' => $n, 'n_exposed' => $n1, 'n_unexposed' => $n0, 'events' => $e1,
              'risk_exposed' => $n1 > 0 ? $a / $n1 : null, 'risk_unexposed' => $n0 > 0 ? $c / $n0 : null,
              'rr' => null, 'rr_lo' => null, 'rr_hi' => null, 'or' => null, 'or_lo' => null, 'or_hi' => null, 'rd' => null, 'rd_lo' => null, 'rd_hi' => null,
              'p' => null, 'test' => null, 'corrected' => false, 'evaluable' => false, 'min_expected' => null];
        if ($n1 === 0 || $n0 === 0 || $e1 === 0 || $e0 === 0) { return $r; }       // une marge nulle : comparaison impossible
        $r['evaluable'] = true;
        $r['min_expected'] = min($n1 * $e1, $n1 * $e0, $n0 * $e1, $n0 * $e0) / $n;
        // p-value : Pearson si tous les effectifs théoriques ≥ 5, sinon Fisher exact
        if ($r['min_expected'] >= 5) {
            $chi = $n * ($a * $d - $b * $c) ** 2 / ($n1 * $n0 * $e1 * $e0);
            $r['p'] = self::pChi2($chi); $r['test'] = 'Khi-deux de Pearson';
        } else { $r['p'] = self::fisher($a, $b, $c, $d); $r['test'] = 'Test exact de Fisher'; }
        // estimations (correction de Haldane-Anscombe si une cellule est nulle)
        $corr = ($a === 0 || $b === 0 || $c === 0 || $d === 0); $r['corrected'] = $corr;
        [$A, $B, $C, $D] = $corr ? [$a + .5, $b + .5, $c + .5, $d + .5] : [$a, $b, $c, $d];
        $or = ($A * $D) / ($B * $C); $se = sqrt(1 / $A + 1 / $B + 1 / $C + 1 / $D);
        $r['or'] = $or; $r['or_lo'] = exp(log($or) - self::Z * $se); $r['or_hi'] = exp(log($or) + self::Z * $se);
        $rr = ($A / ($A + $B)) / ($C / ($C + $D)); $se = sqrt(1 / $A - 1 / ($A + $B) + 1 / $C - 1 / ($C + $D));
        $r['rr'] = $rr; $r['rr_lo'] = exp(log($rr) - self::Z * $se); $r['rr_hi'] = exp(log($rr) + self::Z * $se);
        $p1 = $a / $n1; $p0 = $c / $n0; $se = sqrt($p1 * (1 - $p1) / $n1 + $p0 * (1 - $p0) / $n0);
        $r['rd'] = $p1 - $p0; $r['rd_lo'] = $r['rd'] - self::Z * $se; $r['rd_hi'] = $r['rd'] + self::Z * $se;
        return $r;
    }

    /**
     * OR de Mantel-Haenszel (ajusté sur les strates), IC95 % de Robins-Breslow-Greenland, p du test de Cochran-Mantel-Haenszel.
     * @param list<array{0:int,1:int,2:int,3:int}> $strata [a,b,c,d] par strate
     * @return ?array{or:float,lo:float,hi:float,p:float,strata:int}
     */
    public static function mantelHaenszel(array $strata): ?array {
        $R = 0.0; $S = 0.0; $PR = 0.0; $PSQR = 0.0; $QS = 0.0; $sumA = 0.0; $E = 0.0; $V = 0.0; $used = 0;
        foreach ($strata as [$a, $b, $c, $d]) {
            $n = $a + $b + $c + $d; if ($n < 2) { continue; }
            $n1 = $a + $b; $n0 = $c + $d; $e1 = $a + $c; $e0 = $b + $d;
            if ($n1 === 0 || $n0 === 0 || $e1 === 0 || $e0 === 0) { continue; }       // strate non informative
            $used++;
            $r = $a * $d / $n; $s = $b * $c / $n; $P = ($a + $d) / $n; $Q = ($b + $c) / $n;
            $R += $r; $S += $s; $PR += $P * $r; $PSQR += $P * $s + $Q * $r; $QS += $Q * $s;
            $sumA += $a; $E += $n1 * $e1 / $n; $V += $n1 * $n0 * $e1 * $e0 / ($n * $n * ($n - 1));
        }
        if ($used === 0 || $R <= 0 || $S <= 0 || $V <= 0) { return null; }
        $or = $R / $S; $se = sqrt($PR / (2 * $R * $R) + $PSQR / (2 * $R * $S) + $QS / (2 * $S * $S));
        $chi = ($sumA - $E) ** 2 / $V;
        return ['or' => $or, 'lo' => exp(log($or) - self::Z * $se), 'hi' => exp(log($or) + self::Z * $se), 'p' => self::pChi2($chi), 'strata' => $used];
    }

    /** Correction de Benjamini-Hochberg (FDR) ; renvoie les q dans l'ordre d'entrée (null conservé). */
    public static function bh(array $p): array {
        $idx = array_keys(array_filter($p, fn($v) => $v !== null)); $m = count($idx);
        usort($idx, fn($i, $j) => $p[$i] <=> $p[$j]);
        $q = array_fill_keys(array_keys($p), null); $min = 1.0;
        for ($r = $m; $r >= 1; $r--) { $i = $idx[$r - 1]; $min = min($min, $p[$i] * $m / $r); $q[$i] = min(1.0, $min); }
        return $q;
    }

    // ── mise en forme (français) ────────────────────────────────────────────
    public static function fmtP(?float $p): string {
        if ($p === null) { return '—'; }
        if ($p < 0.001) { return '< 0,001'; }
        return number_format($p, $p < 0.01 ? 4 : 3, ',', '');
    }
    public static function fmtNum(?float $x, int $d = 2): string {
        if ($x === null || is_nan($x)) { return '—'; }
        if ($x >= 1000) { return '> 1000'; }
        return number_format($x, $d, ',', ' ');
    }

    /**
     * Phrase de lecture prudente (formulations de rédaction recommandées : « différence statistiquement significative au seuil de 5 % »,
     * jamais « prouvé » ; un résultat non significatif n'est pas une preuve d'absence d'effet ; IC95 % large = estimation imprécise).
     */
    public static function reading(string $exposure, string $outcome, array $t, bool $pctInline = true): string {
        if (!$t['evaluable']) { return 'Comparaison impossible : un des groupes ou aucun événement dans l\'échantillon.'; }
        $pc = fn(?float $x) => number_format((float) $x * 100, 1, ',', ' ') . ' %';
        $s = $exposure . ' : ' . $outcome . ' chez ' . $pc($t['risk_exposed']) . ' des exposés (' . $t['a'] . '/' . $t['n_exposed'] . ') contre ' . $pc($t['risk_unexposed']) . ' des non exposés (' . $t['c'] . '/' . $t['n_unexposed'] . ')'
           . ' ; OR = ' . self::fmtNum($t['or']) . ' (IC95 % ' . self::fmtNum($t['or_lo']) . ' à ' . self::fmtNum($t['or_hi']) . '), p ' . (($t['p'] ?? 1) < 0.001 ? '' : '= ') . self::fmtP($t['p']) . '. ';
        $excl = $t['or_lo'] > 1 || $t['or_hi'] < 1; $sig = $t['p'] < self::ALPHA;
        if ($sig && $excl) { $s .= 'Différence statistiquement significative au seuil de 5 % : ' . ($t['or'] > 1 ? 'odds plus élevées' : 'odds plus faibles') . ' chez les exposés, l\'IC95 % exclut 1.'; }
        elseif ($sig) { $s .= 'p < 0,05 mais l\'IC95 % de l\'OR contient 1 (corrigé ou instable) : à interpréter avec prudence.'; }
        else { $s .= 'Pas de différence statistiquement significative au seuil de 5 % ; cela ne prouve pas l\'absence d\'effet' . ($t['or_hi'] / max($t['or_lo'], 1e-9) > 5 ? ' (IC95 % large : estimation imprécise).' : '.'); }
        if ($t['corrected']) { $s .= ' Une cellule est nulle : correction de Haldane-Anscombe (+0,5).'; }
        return $s . ' Association brute, non causale.';
    }
}
