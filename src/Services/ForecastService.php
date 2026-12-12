<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Prévision à court terme du nombre de cas par semaine (agrégats uniquement).
 * Modèles simples et comparables : naïf, moyenne mobile 4 sem., lissage exponentiel (SES), Holt amorti, tendance de Poisson (6 dernières semaines).
 * Le meilleur modèle est choisi par un backtest en origine glissante (MAE moyenne sur les horizons 1 à 4 semaines) ;
 * les intervalles sont les quantiles empiriques des erreurs absolues du backtest. Prévision exploratoire, non un scénario officiel.
 */
final class ForecastService
{
    public const BACK_H = 4;          // horizon évalué par le backtest
    public const BACK_ORIGINS = 12;   // nombre max d'origines de backtest
    public const MIN_TRAIN = 10;      // semaines minimales avant la 1re origine
    public const TREND_WEEKS = 6;     // fenêtre de la tendance de Poisson

    public const MODELS = ['naive' => 'Naïf (dernière valeur)', 'ma4' => 'Moyenne mobile 4 sem.', 'ses' => 'Lissage exponentiel (SES)', 'holt' => 'Holt amorti', 'poisson' => 'Tendance de Poisson (6 sem.)'];

    // ── modèles : chacun renvoie les h prévisions ─────────────────────────────
    private static function fcNaive(array $y, int $h): array { return array_fill(0, $h, (float) end($y)); }
    private static function fcMa4(array $y, int $h): array { $s = array_slice($y, -4); return array_fill(0, $h, array_sum($s) / count($s)); }

    /** SES : alpha choisi par grille en minimisant la SCE des prévisions à 1 pas. */
    public static function ses(array $y): array {
        $best = null;
        foreach ([0.1, 0.2, 0.3, 0.4, 0.5, 0.6, 0.7, 0.8, 0.9] as $a) {
            $l = (float) $y[0]; $sse = 0.0;
            for ($i = 1, $n = count($y); $i < $n; $i++) { $e = $y[$i] - $l; $sse += $e * $e; $l += $a * $e; }
            if ($best === null || $sse < $best['sse']) { $best = ['alpha' => $a, 'level' => $l, 'sse' => $sse]; }
        }
        return $best;
    }
    private static function fcSes(array $y, int $h): array { return array_fill(0, $h, self::ses($y)['level']); }

    /** Holt à tendance amortie : (alpha, beta, phi) par grille. */
    public static function holt(array $y): array {
        $best = null; $n = count($y);
        foreach ([0.2, 0.4, 0.6, 0.8] as $a) { foreach ([0.05, 0.1, 0.2, 0.4] as $b) { foreach ([0.8, 0.9, 0.98] as $phi) {
            $l = (float) $y[0]; $t = $n > 1 ? (float) ($y[1] - $y[0]) : 0.0; $sse = 0.0;
            for ($i = 1; $i < $n; $i++) {
                $f = $l + $phi * $t; $e = $y[$i] - $f; $sse += $e * $e;
                $ln = $f + $a * $e; $t = $phi * $t + $b * $e; $l = $ln;     // forme « correction d'erreur »
            }
            if ($best === null || $sse < $best['sse']) { $best = ['alpha' => $a, 'beta' => $b, 'phi' => $phi, 'level' => $l, 'trend' => $t, 'sse' => $sse]; }
        } } }
        return $best;
    }
    private static function fcHolt(array $y, int $h): array {
        $m = self::holt($y); $o = []; $cum = 0.0; $pk = 1.0;
        for ($k = 1; $k <= $h; $k++) { $pk *= $m['phi']; $cum += $pk; $o[] = max(0.0, $m['level'] + $cum * $m['trend']); }
        return $o;
    }

    /**
     * Régression de Poisson log-linéaire log μ = a + b·t sur les k dernières semaines (IRLS), dispersion de Pearson (quasi-Poisson).
     * @return array{a:float,b:float,se_b:float,phi:float,n:int}
     */
    public static function poissonTrend(array $y, int $k = self::TREND_WEEKS): array {
        $y = array_map('floatval', array_slice($y, -$k)); $n = count($y);
        $a = log(max(array_sum($y) / max(1, $n), 0.5)); $b = 0.0;
        $S = [[0, 0], [0, 0]];
        for ($it = 0; $it < 50; $it++) {
            $s0 = $s1 = $s2 = $g0 = $g1 = 0.0;
            for ($t = 0; $t < $n; $t++) { $mu = exp($a + $b * $t); $s0 += $mu; $s1 += $mu * $t; $s2 += $mu * $t * $t; $g0 += $y[$t] - $mu; $g1 += ($y[$t] - $mu) * $t; }
            $det = $s0 * $s2 - $s1 * $s1; if ($det <= 1e-12) { break; }
            $da = ($s2 * $g0 - $s1 * $g1) / $det; $db = (-$s1 * $g0 + $s0 * $g1) / $det;
            $a += $da; $b += $db; $S = [[$s0, $s1], [$s1, $s2]];
            if (abs($da) + abs($db) < 1e-10) { break; }
        }
        $s0 = $s1 = $s2 = $x2 = 0.0;
        for ($t = 0; $t < $n; $t++) { $mu = exp($a + $b * $t); $s0 += $mu; $s1 += $mu * $t; $s2 += $mu * $t * $t; $x2 += $mu > 0 ? ($y[$t] - $mu) ** 2 / $mu : 0.0; }
        $det = $s0 * $s2 - $s1 * $s1; $phi = $n > 2 ? max(1.0, $x2 / ($n - 2)) : 1.0;
        $var = $det > 1e-12 ? $s0 / $det : INF;
        return ['a' => $a, 'b' => $b, 'se_b' => sqrt($phi * $var), 'phi' => $phi, 'n' => $n];
    }
    private static function fcPoisson(array $y, int $h): array {
        $m = self::poissonTrend($y); $n = $m['n']; $b = max(-0.5, min(0.5, $m['b'])); $o = [];   // pente bornée : pas d'explosion
        for ($k = 1; $k <= $h; $k++) { $o[] = exp($m['a'] + $b * ($n - 1 + $k)); }
        return $o;
    }

    private static function forecast(string $model, array $y, int $h): array {
        return match ($model) {
            'naive' => self::fcNaive($y, $h), 'ma4' => self::fcMa4($y, $h), 'ses' => self::fcSes($y, $h),
            'holt' => self::fcHolt($y, $h), default => self::fcPoisson($y, $h),
        };
    }

    // ── backtest ────────────────────────────────────────────────────────────
    /** @return array<string,array{errors:array<int,list<float>>,pairs:list<array>}> erreurs signées (prévu − observé) par horizon, par modèle */
    public static function backtest(array $y): array {
        $n = count($y); $H = self::BACK_H; $out = [];
        $last = $n - $H;                                   // dernière origine : il reste H semaines observées
        $first = max(self::MIN_TRAIN, $last - self::BACK_ORIGINS + 1);
        foreach (array_keys(self::MODELS) as $m) {
            $err = array_fill(1, $H, []); $pairs = [];
            for ($o = $first; $o <= $last; $o++) {
                $train = array_slice($y, 0, $o); $f = self::forecast($m, $train, $H);
                for ($k = 1; $k <= $H; $k++) { $obs = $y[$o + $k - 1]; $err[$k][] = $f[$k - 1] - $obs; $pairs[] = [$o, $k, $f[$k - 1], $obs]; }
            }
            $out[$m] = ['errors' => $err, 'pairs' => $pairs];
        }
        return $out;
    }
    public static function metrics(array $pairs): array {
        $n = count($pairs); if (!$n) { return ['mae' => null, 'rmse' => null, 'smape' => null, 'n' => 0]; }
        $a = $s = $sm = 0.0;
        foreach ($pairs as [, , $f, $y]) { $e = $f - $y; $a += abs($e); $s += $e * $e; $d = abs($f) + abs($y); $sm += $d > 0 ? 2 * abs($e) / $d : 0.0; }
        return ['mae' => $a / $n, 'rmse' => sqrt($s / $n), 'smape' => $sm / $n * 100, 'n' => $n];
    }
    /** Quantile empirique (type 7, comme numpy par défaut). */
    public static function quantile(array $v, float $p): float {
        sort($v); $n = count($v); if ($n === 1) { return (float) $v[0]; }
        $h = ($n - 1) * $p; $i = (int) floor($h); $j = min($n - 1, $i + 1);
        return $v[$i] + ($h - $i) * ($v[$j] - $v[$i]);
    }

    /**
     * @param array<string,int|float> $weekly semaine ISO => nombre de cas
     * @param int $trim nombre de dernières semaines écartées (notification incomplète)
     */
    public static function run(array $weekly, int $horizon = 4, int $trim = 1): array {
        $horizon = max(1, min(8, $horizon)); $trim = max(0, min(4, $trim));
        $labels = array_keys($weekly); $vals = array_map('floatval', array_values($weekly));
        if ($trim > 0 && count($vals) > $trim) { $labels = array_slice($labels, 0, -$trim); $vals = array_slice($vals, 0, -$trim); }
        $n = count($vals);
        $res = ['ok' => false, 'n_weeks' => $n, 'trim' => $trim, 'horizon' => $horizon, 'labels' => $labels, 'observed' => $vals, 'warnings' => []];
        if ($n < self::MIN_TRAIN + self::BACK_H + 3) {
            $res['warnings'][] = 'Série trop courte (' . $n . ' semaines) : au moins ' . (self::MIN_TRAIN + self::BACK_H + 3) . ' semaines sont nécessaires pour une prévision évaluée.';
            return $res;
        }
        $bt = self::backtest($vals); $models = [];
        foreach ($bt as $m => $r) {
            $all = $r['pairs']; $mt = self::metrics($all); $per = [];
            for ($k = 1; $k <= self::BACK_H; $k++) { $e = $r['errors'][$k]; $per[$k] = $e ? array_sum(array_map('abs', $e)) / count($e) : null; }
            $models[$m] = ['label' => self::MODELS[$m]] + $mt + ['mae_by_h' => $per];
        }
        $best = 'naive'; foreach ($models as $m => $v) { if ($v['mae'] < $models[$best]['mae'] - 1e-12) { $best = $m; } }
        $fc = self::forecast($best, $vals, $horizon);
        $nOrig = count($bt[$best]['errors'][1]); $weak = $nOrig < 8;
        if ($weak) { $res['warnings'][] = 'Backtest court (' . $nOrig . ' origines) : les intervalles sont indicatifs.'; }
        $future = []; [$yy, $ww] = array_map('intval', explode('-W', (string) end($labels)));
        $d = (new \DateTimeImmutable())->setISODate($yy, $ww);
        $rows = [];
        for ($k = 1; $k <= $horizon; $k++) {
            $d = $d->modify('+1 week'); $kk = min($k, self::BACK_H);
            $abs = array_map('abs', $bt[$best]['errors'][$kk]);
            $q80 = self::quantile($abs, 0.80); $q95 = self::quantile($abs, 0.95);
            if ($k > self::BACK_H) { $sc = sqrt($k / self::BACK_H); $q80 *= $sc; $q95 *= $sc; }   // élargissement au-delà de l'horizon évalué
            $rows[] = ['week' => $d->format('o') . '-W' . $d->format('W'), 'h' => $k, 'point' => $fc[$k - 1],
                       'lo80' => max(0.0, $fc[$k - 1] - $q80), 'hi80' => $fc[$k - 1] + $q80, 'lo95' => max(0.0, $fc[$k - 1] - $q95), 'hi95' => $fc[$k - 1] + $q95];
        }
        $tr = self::poissonTrend($vals); $b = $tr['b']; $se = $tr['se_b'];
        $g = ['pct' => (exp($b) - 1) * 100, 'lo' => (exp($b - 1.96 * $se) - 1) * 100, 'hi' => (exp($b + 1.96 * $se) - 1) * 100, 'weeks' => $tr['n'], 'phi' => $tr['phi'],
              'double' => $b > 1e-9 ? log(2) / $b : null, 'half' => $b < -1e-9 ? log(2) / -$b : null,
              'trend' => ($b - 1.96 * $se > 0) ? 'hausse' : (($b + 1.96 * $se < 0) ? 'baisse' : 'stable')];
        if (array_sum(array_slice($vals, -self::TREND_WEEKS)) < 20) { $res['warnings'][] = 'Moins de 20 cas sur les ' . self::TREND_WEEKS . ' dernières semaines : la tendance est très incertaine.'; }
        return array_replace($res, ['ok' => true, 'models' => $models, 'best' => $best, 'forecast' => $rows, 'growth' => $g, 'origins' => $nOrig,
                       'sum_next' => array_sum(array_column($rows, 'point')), 'backtest_pairs' => $bt[$best]['pairs']]);
    }

    public static function csv(array $res, array $filters, string $user): string {
        $o = fopen('php://temp', 'r+'); fwrite($o, "\xEF\xBB\xBF");
        fwrite($o, '# Prévision hebdomadaire — exploratoire ; généré par ' . $user . ' le ' . date('Y-m-d H:i') . "\n");
        foreach ($filters as $k => $v) { fwrite($o, '# ' . $k . ' : ' . $v . "\n"); }
        fputcsv($o, ['semaine', 'type', 'valeur', 'bas80', 'haut80', 'bas95', 'haut95'], ';');
        foreach ($res['labels'] ?? [] as $i => $w) { fputcsv($o, [$w, 'observé', $res['observed'][$i], '', '', '', ''], ';'); }
        foreach ($res['forecast'] ?? [] as $r) { fputcsv($o, [$r['week'], 'prévu (' . ($res['models'][$res['best']]['label'] ?? '') . ')', round($r['point'], 1), round($r['lo80'], 1), round($r['hi80'], 1), round($r['lo95'], 1), round($r['hi95'], 1)], ';'); }
        rewind($o); return (string) stream_get_contents($o);
    }
}
