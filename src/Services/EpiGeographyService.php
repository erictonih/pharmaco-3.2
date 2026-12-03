<?php
declare(strict_types=1);
namespace Pharmaco\Services;

use DateTimeImmutable;

/**
 * Service : répartition géographique (par région / district / cartes).
 */
final class EpiGeographyService
{
    public function __construct(private MpoxDataset $ds) {}

    /** Répartition géographique. */
    public function geography(): array {
        $by = static function (array $cases, string $f): array {
            $o = [];
            foreach ($cases as $x) {
                $k = $x[$f]; $o[$k] ??= ['total' => 0, 'confirmed' => 0, 'deaths' => 0];
                $o[$k]['total']++; if ($x['status'] === 'confirmed') { $o[$k]['confirmed']++; } if ($x['outcome'] === 'deceased') { $o[$k]['deaths']++; }
            }
            uasort($o, fn($a, $b) => $b['total'] <=> $a['total']);
            return $o;
        };
        $districts = $by($this->ds->cases, 'district');
        // clé carte : district_key -> compteurs (+ nom d'origine)
        $map = [];
        foreach ($this->ds->cases as $x) {
            $k = $x['district_key']; if ($k === '') { continue; }
            $map[$k] ??= ['name' => $x['district'], 'region' => $x['region'], 'total' => 0, 'confirmed' => 0, 'deaths' => 0];
            $map[$k]['total']++; if ($x['status'] === 'confirmed') { $map[$k]['confirmed']++; } if ($x['outcome'] === 'deceased') { $map[$k]['deaths']++; }
        }
        $last = $this->ds->lastDate(); $recent = [];
        if ($last) {
            $from = (new DateTimeImmutable($last))->modify('-27 days')->format('Y-m-d');
            $recent = $by(array_filter($this->ds->cases, fn($x) => $x['date'] !== null && $x['date'] >= $from), 'district');
        }
        return ['regions' => $by($this->ds->cases, 'region'), 'districts' => $districts, 'districts_28d' => $recent, 'map' => $map];
    }
}
