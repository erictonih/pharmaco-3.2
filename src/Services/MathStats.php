<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/** Fonctions spéciales (sans dépendance) : log-gamma, bêta incomplète régularisée, lois t de Student, F de Fisher et normale. */
final class MathStats
{
    public static function lgamma(float $x): float {
        static $c = [676.5203681218851, -1259.1392167224028, 771.32342877765313, -176.61502916214059, 12.507343278686905, -0.13857109526572012, 9.9843695780195716e-6, 1.5056327351493116e-7];
        if ($x < 0.5) { return log(M_PI / abs(sin(M_PI * $x))) - self::lgamma(1 - $x); }
        $x -= 1; $a = 0.99999999999980993; $t = $x + 7.5;
        foreach ($c as $i => $v) { $a += $v / ($x + $i + 1); }
        return 0.5 * log(2 * M_PI) + ($x + 0.5) * log($t) - $t + log($a);
    }
    /** Bêta incomplète régularisée I_x(a, b) (fraction continue de Lentz). */
    public static function incbeta(float $x, float $a, float $b): float {
        if ($x <= 0) { return 0.0; } if ($x >= 1) { return 1.0; }
        $bt = exp(self::lgamma($a + $b) - self::lgamma($a) - self::lgamma($b) + $a * log($x) + $b * log(1 - $x));
        if ($x < ($a + 1) / ($a + $b + 2)) { return $bt * self::cf($x, $a, $b) / $a; }
        return 1 - $bt * self::cf(1 - $x, $b, $a) / $b;
    }
    private static function cf(float $x, float $a, float $b): float {
        $tiny = 1e-300; $qab = $a + $b; $qap = $a + 1; $qam = $a - 1; $c = 1.0; $d = 1 - $qab * $x / $qap; if (abs($d) < $tiny) { $d = $tiny; } $d = 1 / $d; $h = $d;
        for ($m = 1; $m <= 400; $m++) {
            $m2 = 2 * $m; $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
            $d = 1 + $aa * $d; if (abs($d) < $tiny) { $d = $tiny; } $c = 1 + $aa / $c; if (abs($c) < $tiny) { $c = $tiny; } $d = 1 / $d; $h *= $d * $c;
            $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
            $d = 1 + $aa * $d; if (abs($d) < $tiny) { $d = $tiny; } $c = 1 + $aa / $c; if (abs($c) < $tiny) { $c = $tiny; } $d = 1 / $d; $del = $d * $c; $h *= $del;
            if (abs($del - 1) < 1e-14) { break; }
        }
        return $h;
    }
    /** P(|T| > |t|) pour une loi t à df degrés de liberté. */
    public static function tTwoSided(float $t, float $df): float { return $df <= 0 ? 1.0 : min(1.0, self::incbeta($df / ($df + $t * $t), $df / 2, 0.5)); }
    /** Quantile de la loi t (bilatéral : p = 0,975 pour l'IC95 %) par bissection. */
    public static function tQuantile(float $p, float $df): float {
        $lo = 0.0; $hi = 1.0; while (self::tTwoSided($hi, $df) > 2 * (1 - $p) && $hi < 1e6) { $hi *= 2; }
        for ($i = 0; $i < 200; $i++) { $m = ($lo + $hi) / 2; if (self::tTwoSided($m, $df) > 2 * (1 - $p)) { $lo = $m; } else { $hi = $m; } }
        return ($lo + $hi) / 2;
    }
    /** P(F > f) pour une loi F(d1, d2). */
    public static function fSurvival(float $f, float $d1, float $d2): float { return $f <= 0 ? 1.0 : min(1.0, self::incbeta($d2 / ($d2 + $d1 * $f), $d2 / 2, $d1 / 2)); }
    /** Quantile de la loi normale centrée réduite (algorithme d'Acklam, précision ~1e-9, affiné par une étape de Halley). */
    public static function normQuantile(float $p): float {
        $a = [-3.969683028665376e+01, 2.209460984245205e+02, -2.759285104469687e+02, 1.383577518672690e+02, -3.066479806614716e+01, 2.506628277459239e+00];
        $b = [-5.447609879822406e+01, 1.615858368580409e+02, -1.556989798598866e+02, 6.680131188771972e+01, -1.328068155288572e+01];
        $c = [-7.784894002430293e-03, -3.223964580411365e-01, -2.400758277161838e+00, -2.549732539343734e+00, 4.374664141464968e+00, 2.938163982698783e+00];
        $d = [7.784695709041462e-03, 3.224671290700398e-01, 2.445134137142996e+00, 3.754408661907416e+00];
        if ($p <= 0) { return -INF; } if ($p >= 1) { return INF; }
        if ($p < 0.02425) { $q = sqrt(-2 * log($p)); $x = ((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5]) / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1); }
        elseif ($p > 1 - 0.02425) { $q = sqrt(-2 * log(1 - $p)); $x = -((((($c[0] * $q + $c[1]) * $q + $c[2]) * $q + $c[3]) * $q + $c[4]) * $q + $c[5]) / (((($d[0] * $q + $d[1]) * $q + $d[2]) * $q + $d[3]) * $q + 1); }
        else { $q = $p - 0.5; $r = $q * $q; $x = ((((($a[0] * $r + $a[1]) * $r + $a[2]) * $r + $a[3]) * $r + $a[4]) * $r + $a[5]) * $q / ((((($b[0] * $r + $b[1]) * $r + $b[2]) * $r + $b[3]) * $r + $b[4]) * $r + 1); }
        $e = 0.5 * StatsService::erfc(-$x / M_SQRT2) - $p; $u = $e * sqrt(2 * M_PI) * exp($x * $x / 2);
        return $x - $u / (1 + $x * $u / 2);
    }
}
