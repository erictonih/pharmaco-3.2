<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Service : laboratoire (prélèvements, positivité, délai notification → diagnostic, clades).
 */
final class EpiLaboratoryService
{
    public function __construct(private MpoxDataset $ds) {}

    /** Laboratoire : taux de prélèvement, positivité, délai, clades. */
    public function laboratory(): array {
        $labs = []; $clades = []; $delays = []; $conf = $neg = $sampled = 0;
        foreach ($this->ds->cases as $x) {
            if ($x['sampled']) { $sampled++; }
            if ($x['status'] === 'confirmed') { $conf++; } elseif ($x['status'] === 'negative') { $neg++; }
            if ($x['lab'] !== '') { $labs[$x['lab']] ??= ['tested' => 0, 'confirmed' => 0]; $labs[$x['lab']]['tested']++; if ($x['status'] === 'confirmed') { $labs[$x['lab']]['confirmed']++; } }
            if ($x['clade'] !== '') { $clades[$x['clade']] = ($clades[$x['clade']] ?? 0) + 1; }
            if ($x['date'] && $x['diag_date']) {
                $d = (strtotime($x['diag_date']) - strtotime($x['date'])) / 86400;
                if ($d >= 0 && $d <= 60) { $delays[] = $d; }
            }
        }
        arsort($clades);
        return ['sampled' => $sampled, 'sampling_rate' => EpiStats::pct($sampled, count($this->ds->cases)),
                'positivity' => EpiStats::pct($conf, $conf + $neg), 'labs' => $labs, 'clades' => $clades,
                'delay_median_days' => EpiStats::median($delays), 'delay_n' => count($delays)];
    }
}
