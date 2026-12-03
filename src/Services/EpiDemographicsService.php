<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Service : âge, sexe, sex-ratio, VIH, vaccination, grossesse, lien épidémiologique.
 */
final class EpiDemographicsService
{
    public function __construct(private MpoxDataset $ds) {}

    /** Âge, sexe, VIH, vaccination, grossesse. */
    public function demographics(): array {
        $pyr = []; foreach (MpoxDataset::AGE_GROUPS as $g) { $pyr[$g] = ['M' => 0, 'F' => 0, 'U' => 0]; }
        $sex = ['M' => 0, 'F' => 0, 'U' => 0]; $hiv = []; $vac = ['yes' => 0, 'no' => 0, 'unknown' => 0]; $preg = 0; $unknownAge = 0; $link = 0;
        foreach ($this->ds->cases as $x) {
            $sex[$x['sex']]++;
            if ($x['age'] === null) { $unknownAge++; } else { $pyr[$x['age_group']][$x['sex']]++; }
            $hiv[$x['hiv']] = ($hiv[$x['hiv']] ?? 0) + 1; $vac[$x['vaccinated']]++;
            if ($x['pregnant']) { $preg++; } if ($x['epi_link']) { $link++; }
        }
        $total = count($this->ds->cases);
        $ratioByAge = [];
        foreach ($pyr as $g => $c) { $ratioByAge[$g] = ['M' => $c['M'], 'F' => $c['F'], 'ratio' => $c['F'] > 0 ? round($c['M'] / $c['F'], 2) : null]; }
        return ['age_sex' => $pyr, 'sex_ratio_by_age' => $ratioByAge, 'sex' => $sex, 'sex_ratio_mf' => $sex['F'] > 0 ? round($sex['M'] / $sex['F'], 2) : null,
                'unknown_age' => $unknownAge, 'hiv' => $hiv, 'vaccination' => $vac, 'pregnant' => $preg,
                'epi_link_pct' => EpiStats::pct($link, $total)];
    }
}
