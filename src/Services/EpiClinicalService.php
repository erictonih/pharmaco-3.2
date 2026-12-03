<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Service : évolution clinique, hospitalisation, létalité par tranche d'âge.
 */
final class EpiClinicalService
{
    public function __construct(private MpoxDataset $ds) {}

    /** Évolution clinique, hospitalisation, létalité par tranche d'âge. */
    public function clinical(): array {
        $out = ['favorable' => 0, 'deceased' => 0, 'other' => 0, 'unknown' => 0]; $byAge = [];
        foreach (MpoxDataset::AGE_GROUPS as $g) { $byAge[$g] = ['cases' => 0, 'deaths' => 0, 'hospitalised' => 0]; }
        $raw = [];
        foreach ($this->ds->cases as $x) {
            $out[$x['outcome']]++;
            if ($x['raw_evolution'] !== '') { $raw[$x['raw_evolution']] = ($raw[$x['raw_evolution']] ?? 0) + 1; }
            if (isset($byAge[$x['age_group']])) {
                $byAge[$x['age_group']]['cases']++;
                if ($x['outcome'] === 'deceased') { $byAge[$x['age_group']]['deaths']++; }
                if ($x['hospitalised']) { $byAge[$x['age_group']]['hospitalised']++; }
            }
        }
        foreach ($byAge as &$b) { $b['cfr'] = EpiStats::pct($b['deaths'], $b['cases']); $b['hosp_rate'] = EpiStats::pct($b['hospitalised'], $b['cases']); }
        unset($b); arsort($raw);
        return ['outcomes' => $out, 'by_age' => $byAge, 'evolution_values' => $raw];
    }
}
