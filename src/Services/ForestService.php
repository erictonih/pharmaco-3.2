<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Forêt aléatoire (Breiman) de classification, sans dépendance : arbres CART (Gini) sur échantillons bootstrap, sous-ensemble aléatoire de variables à chaque nœud.
 * Évaluation HONNÊTE « out-of-bag » : chaque dossier n'est prédit que par les arbres qui ne l'ont pas vu dans leur bootstrap (AUC + IC de Hanley-McNeil, Brier, calibration, courbe ROC).
 * Importance par permutation OOB (hausse de l'erreur quadratique) et par réduction d'impureté (MDI) ; dépendance partielle ; arbre illustratif de profondeur 3.
 * Exploratoire, non diagnostique ; aucune donnée individuelle en sortie.
 */
final class ForestService
{
    public const TREES = 100;
    public const MAX_DEPTH = 6;
    public const MIN_LEAF = 5;
    public const MAX_ROWS = 4000;
    public const SEED = 424242;
    public const PD_ROWS = 800;

    /**
     * Fait croître un arbre sur les lignes $ids (poids entiers $w[i]) ; variables binaires (x = 0/1).
     * @return array{f:list<int>,l:list<int>,r:list<int>,v:list<float>,n:list<int>,w:list<float>,gain:list<float>} nœud 0 = racine ; f = -1 pour une feuille
     */
    public static function grow(array $X, array $y, array $w, array $ids, int $p, int $mtry, int $maxDepth, int $minLeaf, int $seed): array {
        mt_srand($seed); $T = ['f' => [], 'l' => [], 'r' => [], 'v' => [], 'n' => [], 'w' => [], 'gain' => []];
        $rec = function (array $ids, int $depth) use (&$rec, &$T, $X, $y, $w, $p, $mtry, $maxDepth, $minLeaf): int {
            $W = 0.0; $S = 0.0; foreach ($ids as $i) { $W += $w[$i]; $S += $w[$i] * $y[$i]; }
            $id = count($T['f']); $T['f'][] = -1; $T['l'][] = -1; $T['r'][] = -1; $T['v'][] = $W > 0 ? $S / $W : 0.0; $T['n'][] = count($ids); $T['w'][] = $W; $T['gain'][] = 0.0;
            if ($depth >= $maxDepth || count($ids) < 2 * $minLeaf || $S <= 0 || $S >= $W) { return $id; }
            $feat = range(0, $p - 1); for ($i = $p - 1; $i > 0; $i--) { $j = mt_rand(0, $i); [$feat[$i], $feat[$j]] = [$feat[$j], $feat[$i]]; }
            $pp = $S / $W; $gp = 2 * $pp * (1 - $pp) * $W; $best = null; $checked = 0;
            foreach ($feat as $j) {
                if ($best !== null && $checked >= $mtry) { break; } $checked++;
                $W1 = $S1 = 0.0; $c1 = 0; foreach ($ids as $i) { if ($X[$i][$j] > 0.5) { $W1 += $w[$i]; $S1 += $w[$i] * $y[$i]; $c1++; } }
                $c0 = count($ids) - $c1; if ($c1 < $minLeaf || $c0 < $minLeaf) { continue; }
                $W0 = $W - $W1; $S0 = $S - $S1; $q1 = $S1 / $W1; $q0 = $S0 / $W0;
                $gain = $gp - 2 * $q1 * (1 - $q1) * $W1 - 2 * $q0 * (1 - $q0) * $W0;
                if ($gain > 1e-12 && ($best === null || $gain > $best[1] + 1e-12)) { $best = [$j, $gain]; }
            }
            if ($best === null) { return $id; }
            $L = $R = []; foreach ($ids as $i) { if ($X[$i][$best[0]] > 0.5) { $R[] = $i; } else { $L[] = $i; } }
            $T['f'][$id] = $best[0]; $T['gain'][$id] = $best[1];
            $T['l'][$id] = $rec($L, $depth + 1); $T['r'][$id] = $rec($R, $depth + 1);   // gauche = variable absente (0), droite = présente (1)
            return $id;
        };
        $rec($ids, 0); return $T;
    }
    public static function predictRow(array $T, array $x): float { $k = 0; while ($T['f'][$k] >= 0) { $k = $x[$T['f'][$k]] > 0.5 ? $T['r'][$k] : $T['l'][$k]; } return $T['v'][$k]; }

    /**
     * @param array $opt trees, depth, leaf, mtry, bootstrap (bool), debug, min_events
     */
    public static function run(array $rows, array $symptoms, string $outcome = 'hosp', array $opt = []): array {
        $outcome = isset(AssociationService::OUTCOMES[$outcome]) ? $outcome : 'hosp';
        $d = ClassifierService::design($rows, $symptoms, $outcome); $X = $d['X']; $y = $d['y']; $n = count($y); $p = count($d['names']);
        $nT = max(1, min(300, (int) ($opt['trees'] ?? self::TREES))); $depth = (int) ($opt['depth'] ?? self::MAX_DEPTH); $leaf = (int) ($opt['leaf'] ?? self::MIN_LEAF);
        $mtry = max(1, min($p, (int) ($opt['mtry'] ?? (int) floor(sqrt($p))))); $boot = (bool) ($opt['bootstrap'] ?? true); $min = (int) ($opt['min_events'] ?? ClassifierService::MIN_EVENTS);
        $res = ['ok' => false, 'outcome_label' => AssociationService::OUTCOMES[$outcome][0], 'n' => $n, 'events' => array_sum($y), 'warnings' => [], 'params' => ['trees' => $nT, 'depth' => $depth, 'leaf' => $leaf, 'mtry' => $mtry, 'p' => $p]];
        if ($res['events'] < $min || $n - $res['events'] < $min) { $res['warnings'][] = 'Forêt non ajustée : au moins ' . $min . ' dossiers avec et sans l\'issue sont nécessaires.'; return $res; }
        if ($n > self::MAX_ROWS) {
            mt_srand(self::SEED); $keep = range(0, $n - 1); for ($i = $n - 1; $i > 0; $i--) { $j = mt_rand(0, $i); [$keep[$i], $keep[$j]] = [$keep[$j], $keep[$i]]; } $keep = array_slice($keep, 0, self::MAX_ROWS); sort($keep);
            $X = array_map(fn($i) => $X[$i], $keep); $y = array_map(fn($i) => $y[$i], $keep); $res['warnings'][] = 'Échantillon aléatoire de ' . self::MAX_ROWS . ' dossiers (sur ' . $n . ') pour limiter le temps de calcul.'; $n = self::MAX_ROWS;
        }
        $nE = array_sum($y); $nN = $n - $nE; $res['n'] = $n; $res['events'] = $nE;
        if ($nE / $p < 10) { $res['warnings'][] = 'Peu d\'événements par variable (' . round($nE / $p, 1) . ') : la forêt peut mémoriser le bruit ; se fier à l\'évaluation OOB, jamais à l\'ajustement.'; }
        $trees = []; $oobS = array_fill(0, $n, 0.0); $oobC = array_fill(0, $n, 0); $oobIdx = []; $mdi = array_fill(0, $p, 0.0);
        for ($b = 0; $b < $nT; $b++) {
            mt_srand(self::SEED + $b * 7919 + 1); $w = array_fill(0, $n, $boot ? 0 : 1);
            if ($boot) { for ($k = 0; $k < $n; $k++) { $w[mt_rand(0, $n - 1)]++; } }
            $in = []; $oob = []; foreach ($w as $i => $c) { if ($c > 0) { $in[] = $i; } else { $oob[] = $i; } }
            $T = self::grow($X, $y, $w, $in, $p, $mtry, $depth, $leaf, self::SEED + $b); $trees[] = $T; $oobIdx[] = $oob;
            foreach ($oob as $i) { $oobS[$i] += self::predictRow($T, $X[$i]); $oobC[$i]++; }
            foreach ($T['f'] as $k => $f) { if ($f >= 0) { $mdi[$f] += $T['gain'][$k]; } }
        }
        $use = array_keys(array_filter($oobC)); $pred = []; $yy = []; foreach ($use as $i) { $pred[] = $oobS[$i] / $oobC[$i]; $yy[] = $y[$i]; }
        $m = count($use); $np = array_sum($yy); $res['oob_rows'] = $m;
        if ($m < 20 || $np === 0 || $np === $m) {
            $res['warnings'][] = 'Pas assez de dossiers hors sac pour évaluer la forêt.';
            if (!empty($opt['debug'])) { $res['dbg'] = ['X' => $X, 'y' => $y, 'tree0_pred' => array_map(fn($x) => self::predictRow($trees[0], $x), $X)]; }
            return $res;
        }
        if ($m < $n) { $res['warnings'][] = ($n - $m) . ' dossiers n\'ont été « hors sac » pour aucun arbre (ignorés de l\'évaluation) : augmenter le nombre d\'arbres.'; }
        $auc = ClassifierService::auc($pred, $yy); $ci = ClassifierService::aucCI($auc, $np, $m - $np);
        $prev = $np / $m; $br = $b0 = 0.0; foreach ($pred as $k => $v) { $br += ($v - $yy[$k]) ** 2; $b0 += ($prev - $yy[$k]) ** 2; } $br /= $m; $b0 /= $m;
        $idx = range(0, $m - 1); usort($idx, fn($a, $c) => $pred[$a] <=> $pred[$c]); $cal = [];
        for ($q = 0; $q < 10; $q++) { $s = (int) floor($q * $m / 10); $e = (int) floor(($q + 1) * $m / 10); $mp = $o = 0.0; $c = 0; for ($k = $s; $k < $e; $k++) { $mp += $pred[$idx[$k]]; $o += $yy[$idx[$k]]; $c++; } if ($c) { $cal[] = ['n' => $c, 'pred' => $mp / $c, 'obs' => $o / $c]; } }
        // importance par permutation OOB : hausse de l'erreur quadratique par arbre quand la variable est permutée parmi ses dossiers hors sac
        $imp = []; $perm = [];
        for ($j = 0; $j < $p; $j++) {
            $dl = [];
            foreach ($trees as $b => $T) {
                $oob = $oobIdx[$b]; $c = count($oob); if ($c < 5) { continue; }
                mt_srand(self::SEED + 5000 + $j * 131 + $b); $col = array_map(fn($i) => $X[$i][$j], $oob); for ($i = $c - 1; $i > 0; $i--) { $k = mt_rand(0, $i); [$col[$i], $col[$k]] = [$col[$k], $col[$i]]; }
                $a0 = $a1 = 0.0; foreach ($oob as $t => $i) { $x = $X[$i]; $a0 += (self::predictRow($T, $x) - $y[$i]) ** 2; $x[$j] = $col[$t]; $a1 += (self::predictRow($T, $x) - $y[$i]) ** 2; }
                $dl[] = ($a1 - $a0) / $c;
            }
            $mu = $dl ? array_sum($dl) / count($dl) : 0.0; $v = 0.0; foreach ($dl as $x) { $v += ($x - $mu) ** 2; } $se = count($dl) > 1 ? sqrt($v / (count($dl) - 1) / count($dl)) : 0.0;
            $imp[] = ['name' => $d['names'][$j], 'label' => $d['labels'][$j], 'perm' => $mu, 'se' => $se, 'mdi' => $mdi[$j]];
        }
        $sm = array_sum(array_column($imp, 'mdi')); foreach ($imp as &$r) { $r['mdi'] = $sm > 0 ? $r['mdi'] / $sm : 0.0; } unset($r);
        usort($imp, fn($a, $c) => $c['perm'] <=> $a['perm']);
        // dépendance partielle des 5 variables les plus importantes (sous-échantillon de dossiers, variable forcée à 0 puis à 1)
        $pdRows = array_slice(range(0, $n - 1), 0, min($n, self::PD_ROWS)); $pd = []; $nameIdx = array_flip($d['names']);
        foreach (array_slice($imp, 0, 5) as $r) {
            $j = $nameIdx[$r['name']]; $vals = [];
            foreach ([0.0, 1.0] as $val) { $s = 0.0; foreach ($pdRows as $i) { $x = $X[$i]; $x[$j] = $val; $t = 0.0; foreach ($trees as $T) { $t += self::predictRow($T, $x); } $s += $t / $nT; } $vals[] = $s / count($pdRows); }
            $pd[] = ['label' => $r['label'], 'absent' => $vals[0], 'present' => $vals[1]];
        }
        // arbre illustratif (CART unique, toutes les données, profondeur 3, toutes variables candidates)
        $w1 = array_fill(0, $n, 1); $tr = self::grow($X, $y, $w1, range(0, $n - 1), $p, $p, 3, max(5, (int) round($n * 0.02)), self::SEED);
        $node = function (int $k) use (&$node, $tr, $d): array {
            $o = ['n' => $tr['n'][$k], 'rate' => $tr['v'][$k]]; if ($tr['f'][$k] >= 0) { $o['label'] = $d['labels'][$tr['f'][$k]]; $o['no'] = $node($tr['l'][$k]); $o['yes'] = $node($tr['r'][$k]); } return $o;
        };
        $res = array_replace($res, ['ok' => true, 'auc' => $auc, 'auc_ci' => $ci, 'prevalence' => $prev, 'brier' => $br, 'brier_ref' => $b0, 'brier_skill' => $b0 > 0 ? 1 - $br / $b0 : null,
            'calibration' => $cal, 'roc' => ClassifierService::roc($pred, $yy), 'importance' => $imp, 'pd' => $pd, 'tree' => $node(0), 'useful' => $ci['lo'] > 0.5]);
        if (!$res['useful']) { $res['warnings'][] = 'L\'IC95 % de l\'AUC hors sac inclut 0,5 : la forêt ne discrimine pas mieux que le hasard de façon démontrable.'; }
        if (!empty($opt['debug'])) { $res['dbg'] = ['X' => $X, 'y' => $y, 'oob_rows' => $use, 'oob_pred' => $pred, 'tree0_pred' => array_map(fn($x) => self::predictRow($trees[0], $x), $X), 'tree0' => $trees[0], 'names' => $d['names']]; }
        return $res;
    }

    public static function csv(array $res, array $filters, string $user): string {
        $o = fopen('php://temp', 'r+'); fwrite($o, "\xEF\xBB\xBF");
        fwrite($o, '# Forêt aléatoire exploratoire (non diagnostique) — issue : ' . ($res['outcome_label'] ?? '') . ' ; généré par ' . $user . ' le ' . date('Y-m-d H:i') . "\n");
        foreach ($filters as $k => $v) { fwrite($o, '# ' . $k . ' : ' . $v . "\n"); }
        if (!empty($res['ok'])) { fwrite($o, '# AUC hors sac = ' . round($res['auc'], 3) . ' [' . round($res['auc_ci']['lo'], 3) . ' ; ' . round($res['auc_ci']['hi'], 3) . "]\n"); }
        fputcsv($o, ['variable', 'importance_permutation', 'erreur_type', 'importance_MDI_normalisee'], ';');
        foreach ($res['importance'] ?? [] as $r) { fputcsv($o, [$r['label'], round($r['perm'], 6), round($r['se'], 6), round($r['mdi'], 4)], ';'); }
        rewind($o); return (string) stream_get_contents($o);
    }
}
