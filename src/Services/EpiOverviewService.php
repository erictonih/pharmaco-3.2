<?php
declare(strict_types=1);
namespace Pharmaco\Services;

use DateTimeImmutable;

/**
 * Service : indicateurs clés (compteurs, létalité, hospitalisation, positivité, âge) + tendance récente.
 */
final class EpiOverviewService
{
    public function __construct(private MpoxDataset $ds) {}

    /** Indicateurs clés. */
    public function overview(): array {
        $c = $this->ds->cases; $total = count($c);
        $st = ['confirmed' => 0, 'probable' => 0, 'suspect' => 0, 'negative' => 0, 'unknown' => 0];
        $deaths = $deathsConf = $hosp = $icu = $sampled = $districts = 0; $ages = []; $reg = []; $dist = [];
        foreach ($c as $x) {
            $st[$x['status']]++;
            if ($x['outcome'] === 'deceased') { $deaths++; if ($x['status'] === 'confirmed') { $deathsConf++; } }
            if ($x['hospitalised']) { $hosp++; } if ($x['icu']) { $icu++; } if ($x['sampled']) { $sampled++; }
            if ($x['age'] !== null) { $ages[] = $x['age']; }
            if ($x['region'] !== 'Non renseigné') { $reg[$x['region']] = true; }
            if ($x['district'] !== 'Non renseigné') { $dist[$x['district']] = true; }
        }
        $last = $this->ds->lastDate();
        $trend = $last ? $this->recentTrend($last) : null;
        return [
            'total' => $total, 'status' => $st,
            'deaths' => $deaths, 'cfr_confirmed' => EpiStats::pct($deathsConf, $st['confirmed']),
            'hospitalised' => $hosp, 'hospitalisation_rate' => EpiStats::pct($hosp, $total), 'icu' => $icu,
            'sampled' => $sampled, 'sampling_rate' => EpiStats::pct($sampled, $total),
            'positivity' => EpiStats::pct($st['confirmed'], $st['confirmed'] + $st['negative']),
            'age_median' => EpiStats::median($ages), 'age_mean' => $ages ? round(array_sum($ages) / count($ages), 1) : null,
            'regions' => count($reg), 'districts' => count($dist),
            'first_date' => $this->ds->firstDate(), 'last_date' => $last, 'trend' => $trend,
        ];
    }

    /** Cas des 7 derniers jours vs 7 jours précédents (référence = dernière notification). */
    private function recentTrend(string $last): array {
        $d = new DateTimeImmutable($last);
        $a = $d->modify('-6 days')->format('Y-m-d'); $b = $d->modify('-13 days')->format('Y-m-d');
        $cur = $prev = 0;
        foreach ($this->ds->cases as $x) {
            if ($x['date'] === null) { continue; }
            if ($x['date'] >= $a && $x['date'] <= $last) { $cur++; } elseif ($x['date'] >= $b && $x['date'] < $a) { $prev++; }
        }
        return ['current_7d' => $cur, 'previous_7d' => $prev, 'change_pct' => $prev > 0 ? round(($cur - $prev) / $prev * 100, 0) : null];
    }
}
