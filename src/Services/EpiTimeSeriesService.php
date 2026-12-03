<?php
declare(strict_types=1);
namespace Pharmaco\Services;

use DateTimeImmutable;

/**
 * Service : courbes épidémiques (hebdomadaires ISO avec comblement + mensuelles).
 */
final class EpiTimeSeriesService
{
    public function __construct(private MpoxDataset $ds) {}

    /** Courbe épidémique hebdomadaire (semaines ISO, sans trous) + mensuelle. */
    public function timeSeries(): array {
        $weeks = []; $months = [];
        foreach ($this->ds->cases as $x) {
            if ($x['week'] === null) { continue; }
            $weeks[$x['week']] ??= ['total' => 0, 'confirmed' => 0, 'deaths' => 0];
            $months[$x['ym']] ??= ['total' => 0, 'confirmed' => 0, 'deaths' => 0];
            foreach ([&$weeks[$x['week']], &$months[$x['ym']]] as &$b) {
                $b['total']++; if ($x['status'] === 'confirmed') { $b['confirmed']++; } if ($x['outcome'] === 'deceased') { $b['deaths']++; }
            }
            unset($b);
        }
        ksort($weeks); ksort($months);
        // combler les semaines sans cas
        if ($weeks) {
            $k = array_keys($weeks);
            [$y1, $w1] = array_map('intval', explode('-W', $k[0])); [$y2, $w2] = array_map('intval', explode('-W', end($k)));
            $cur = (new DateTimeImmutable())->setISODate($y1, $w1); $end = (new DateTimeImmutable())->setISODate($y2, $w2);
            $filled = [];
            for ($i = 0; $cur <= $end && $i < 600; $i++, $cur = $cur->modify('+1 week')) {
                $key = $cur->format('o') . '-W' . $cur->format('W');
                $filled[$key] = $weeks[$key] ?? ['total' => 0, 'confirmed' => 0, 'deaths' => 0];
            }
            $weeks = $filled;
        }
        $labels = array_keys($weeks); $tot = array_column($weeks, 'total'); $ma = [];
        foreach ($tot as $i => $_) { $s = array_slice($tot, max(0, $i - 3), min(4, $i + 1)); $ma[] = round(array_sum($s) / count($s), 1); }
        $cum = []; $run = 0; foreach ($tot as $v) { $run += $v; $cum[] = $run; }
        return [
            'weeks' => ['labels' => $labels, 'total' => $tot, 'confirmed' => array_column($weeks, 'confirmed'),
                        'deaths' => array_column($weeks, 'deaths'), 'moving_avg_4w' => $ma, 'cumulative' => $cum],
            'months' => ['labels' => array_keys($months), 'total' => array_column($months, 'total'),
                         'confirmed' => array_column($months, 'confirmed'), 'deaths' => array_column($months, 'deaths')],
        ];
    }
}
