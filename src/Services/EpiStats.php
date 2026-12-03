<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Statistiques mathématiques réutilisées par les services d'analyse épidémiologique.
 */
final class EpiStats
{
    /** Proportion pourcentage (arrondi à $p décimaux, défaut 1) ; dénominateur nul → null. */
    public static function pct(int|float $n, int|float $d, int $p = 1): ?float { return $d > 0 ? round($n / $d * 100, $p) : null; }
    /** Médiane (milier gauche si impair, moyenne des deux milieux si pair) ; tableau vide → null. */
    public static function median(array $v): ?float {
        if (!$v) { return null; }
        sort($v);
        $n = count($v); $m = intdiv($n, 2);
        return $n % 2 ? (float) $v[$m] : ($v[$m - 1] + $v[$m]) / 2;
    }
}
