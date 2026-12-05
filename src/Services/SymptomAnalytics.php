<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Analyses cliniques DESCRIPTIVES (surveillance) — jamais diagnostiques.
 * Règles : dénominateur = dossiers avec description clinique exploitable ; « non mentionné » n'est jamais « absent » ;
 * % toujours accompagnés de n / dénominateur et d'un IC95 % de Wilson ; valeurs réelles affichées (sans masquage des petits effectifs) ;
 * signes intimes (génital/anal) réservés à $canIntimate et jamais cartographiés ; aucune donnée individuelle en sortie.
 */
final class SymptomAnalytics
{
    /** Seuil de sélection des listes (paires, profils) : évite le bruit des combinaisons très rares. */
    public const MIN_CELL = 5;
    /** Seuil d'affichage des cellules : 1 = valeurs réelles affichées (seul un dénominateur nul est remplacé par « — »). */
    public const DISPLAY_MIN = 1;
    public const MAX_DELAY = 120;
    private SymptomParser $parser; private array $byId = []; private array $rows = [];

    public function __construct(private MpoxDataset $ds, private bool $canIntimate = false, ?SymptomParser $parser = null) {
        $this->parser = $parser ?? new SymptomParser();
        foreach ($this->parser->catalog() as $s) { $this->byId[$s['id']] = $s; }
        foreach ($ds->cases as $c) {
            $txt = implode(' ; ', array_filter($c['clin'] ?? [], fn($t) => $this->parser->hasInfo((string) $t)));
            $p = $txt === '' ? ['has_text' => false, 'present' => [], 'absent' => []] : $this->parser->parse($txt);
            $this->rows[] = ['c' => $c, 'desc' => $p['has_text'], 'pres' => array_flip($p['present']), 'abs' => array_flip($p['absent'])];
        }
    }

    /** Lignes analysées (cas + signes détectés), pour les associations statistiques : aucune sortie directe. */
    public function statRows(): array { return $this->rows; }
    /** Signes autorisés pour ce rôle (signes intimes exclus sans droit) : id => libellé. */
    public function statSymptoms(): array {
        $o = []; foreach ($this->ids(fn($s) => true) as $id) { $o[$id] = $this->byId[$id]['label']; } return $o;
    }

    // ── primitives statistiques ─────────────────────────────────────────────
    /** IC95 % de Wilson, en pourcentage. */
    public static function wilson(int $k, int $n): ?array {
        if ($n <= 0) { return null; }
        $z = 1.959964; $p = $k / $n; $z2 = $z * $z;
        $den = 1 + $z2 / $n; $ctr = ($p + $z2 / (2 * $n)) / $den;
        $half = $z * sqrt($p * (1 - $p) / $n + $z2 / (4 * $n * $n)) / $den;
        return [round(max(0, $ctr - $half) * 100, 1), round(min(1, $ctr + $half) * 100, 1)];
    }
    /** Percentile (méthode 7, interpolation linéaire) sur un tableau trié. */
    public static function pct(array $sorted, float $p): float {
        $n = count($sorted); $h = ($n - 1) * $p; $lo = (int) floor($h); $hi = min($n - 1, $lo + 1);
        return $sorted[$lo] + ($h - $lo) * ($sorted[$hi] - $sorted[$lo]);
    }
    /** Cellule : k sur n, % + IC95 ; n = 0 → « — » (sup=true) ; sinon valeurs réelles (seuil DISPLAY_MIN). */
    public static function cell(int $k, int $n): array {
        if ($n < self::DISPLAY_MIN || ($k > 0 && $k < self::DISPLAY_MIN)) { return ['k' => null, 'n' => $n < self::DISPLAY_MIN ? null : $n, 'pct' => null, 'lo' => null, 'hi' => null, 'sup' => true]; }
        $w = self::wilson($k, $n);
        return ['k' => $k, 'n' => $n, 'pct' => round($k / $n * 100, 1), 'lo' => $w[0], 'hi' => $w[1], 'sup' => false];
    }

    private function allowed(string $id): bool { return $this->canIntimate || empty($this->byId[$id]['intime']); }
    private function ids(callable $pred): array { $o = []; foreach ($this->byId as $id => $s) { if ($this->allowed($id) && $pred($s)) { $o[] = $id; } } return $o; }
    private function countPresent(string $id, array $rows): int { $k = 0; foreach ($rows as $r) { if (isset($r['pres'][$id])) { $k++; } } return $k; }
    private function descRows(array $rows): array { return array_values(array_filter($rows, fn($r) => $r['desc'])); }

    private function days(?string $a, ?string $b): ?int {
        if ($a === null || $b === null) { return null; }
        return (int) round((strtotime($b) - strtotime($a)) / 86400);
    }

    // ── construction ────────────────────────────────────────────────────────
    public function build(string $mapSymptom = 'eruption'): array {
        $all = $this->rows; $desc = $this->descRows($all); $nAll = count($all); $nD = count($desc);
        $core = $this->ids(fn($s) => in_array($s['cat'], ['general', 'cutane', 'orl', 'digestif'], true) && empty($s['lesion_type']));
        $freq = $this->frequency($desc, $core);
        $ov = [
            'n_total' => $nAll, 'n_desc' => $nD, 'desc_cell' => self::cell($nD, $nAll),
            'n_confirmed' => count(array_filter($all, fn($r) => $r['c']['status'] === 'confirmed')),
            'top' => array_slice(array_values(array_filter($freq, fn($f) => !$f['cell']['sup'])), 0, 5),
            'eruption' => self::cell($this->countPresent('eruption', $desc), $nD), 'fievre' => self::cell($this->countPresent('fievre', $desc), $nD),
            'adenopathie' => self::cell($this->countPresent('adenopathie', $desc), $nD),
        ];
        return [
            'meta' => ['min_cell' => self::MIN_CELL, 'intimate' => $this->canIntimate, 'generated' => date('c'), 'n_total' => $nAll, 'n_desc' => $nD],
            'overview' => $ov, 'frequency' => $freq,
            'assoc' => $this->associations($desc, $core),
            'chrono' => $this->chronology($all),
            'lesions' => $this->lesions($desc),
            'severity' => $this->severity($all, $desc),
            'map' => $this->map($all, $mapSymptom),
            'quality' => $this->quality($all),
            'map_options' => array_map(fn($id) => ['id' => $id, 'label' => $this->byId[$id]['label']], $this->ids(fn($s) => empty($s['intime']))),
        ];
    }

    private function frequency(array $desc, array $ids): array {
        $nD = count($desc); $out = [];
        foreach ($ids as $id) {
            $k = $this->countPresent($id, $desc); $abs = 0; foreach ($desc as $r) { if (isset($r['abs'][$id])) { $abs++; } }
            $bySex = []; foreach (['M' => 'Hommes', 'F' => 'Femmes'] as $sx => $lab) {
                $sub = array_values(array_filter($desc, fn($r) => $r['c']['sex'] === $sx)); $bySex[$lab] = self::cell($this->countPresent($id, $sub), count($sub));
            }
            $byAge = []; foreach (MpoxDataset::AGE_GROUPS as $g) {
                $sub = array_values(array_filter($desc, fn($r) => $r['c']['age_group'] === $g)); $byAge[$g] = self::cell($this->countPresent($id, $sub), count($sub));
            }
            $out[] = ['id' => $id, 'label' => $this->byId[$id]['label'], 'cat' => $this->byId[$id]['cat'], 'cell' => self::cell($k, $nD),
                      'raw_k' => $k, 'explicit_absent' => $abs, 'by_sex' => $bySex, 'by_age' => $byAge];
        }
        usort($out, fn($a, $b) => $b['raw_k'] <=> $a['raw_k'] ?: strcmp($a['label'], $b['label']));
        foreach ($out as &$o) { unset($o['raw_k']); }   // le compte brut d'une cellule supprimée ne sort jamais
        return $out;
    }

    private function associations(array $desc, array $core): array {
        $nD = count($desc); $freqK = [];
        foreach ($core as $id) { $freqK[$id] = $this->countPresent($id, $desc); }
        arsort($freqK); $cand = array_keys(array_filter($freqK, fn($k) => $k >= self::MIN_CELL));
        $pairs = [];
        for ($i = 0; $i < count($cand); $i++) {
            for ($j = $i + 1; $j < count($cand); $j++) {
                [$a, $b] = [$cand[$i], $cand[$j]]; $ab = 0;
                foreach ($desc as $r) { if (isset($r['pres'][$a], $r['pres'][$b])) { $ab++; } }
                if ($ab < self::MIN_CELL) { continue; }
                $union = $freqK[$a] + $freqK[$b] - $ab;
                $pairs[] = ['a' => $this->byId[$a]['label'], 'b' => $this->byId[$b]['label'], 'cell' => self::cell($ab, $nD),
                            'jaccard' => round($ab / $union, 3), 'b_given_a' => self::cell($ab, $freqK[$a]), 'a_given_b' => self::cell($ab, $freqK[$b]), '_k' => $ab];
            }
        }
        usort($pairs, fn($x, $y) => $y['_k'] <=> $x['_k'] ?: strcmp($x['a'] . $x['b'], $y['a'] . $y['b']));
        $pairs = array_slice($pairs, 0, 15); foreach ($pairs as &$p) { unset($p['_k']); }
        // profils : combinaisons des 6 signes les plus fréquents
        $top = array_slice($cand, 0, 6); $prof = [];
        foreach ($desc as $r) {
            $set = array_values(array_filter($top, fn($id) => isset($r['pres'][$id])));
            if (!$set) { continue; }
            $key = implode('|', $set); $prof[$key] = ($prof[$key] ?? 0) + 1;
        }
        arsort($prof); $profiles = [];
        foreach (array_slice($prof, 0, 12, true) as $key => $k) {
            if ($k < self::MIN_CELL) { continue; }
            $profiles[] = ['signs' => array_map(fn($id) => $this->byId[$id]['label'], explode('|', $key)), 'cell' => self::cell($k, $nD)];
        }
        return ['pairs' => $pairs, 'profiles' => $profiles, 'profile_basis' => array_map(fn($id) => $this->byId[$id]['label'], $top)];
    }

    private function delay(array $rows, callable $get): array {
        $v = []; $neg = 0; $big = 0; $miss = 0;
        foreach ($rows as $r) {
            $d = $get($r['c']); if ($d === null) { $miss++; continue; }
            if ($d < 0) { $neg++; } elseif ($d > self::MAX_DELAY) { $big++; } else { $v[] = $d; }
        }
        sort($v); $n = count($v);
        $res = ['n_valid' => $n, 'n_missing' => $miss, 'n_negative' => $neg, 'n_over' => $big, 'max_allowed' => self::MAX_DELAY,
                'median' => null, 'p25' => null, 'p75' => null, 'min' => null, 'max' => null, 'bins' => []];
        if ($n >= self::DISPLAY_MIN) {
            $res = array_merge($res, ['median' => round(self::pct($v, .5), 1), 'p25' => round(self::pct($v, .25), 1), 'p75' => round(self::pct($v, .75), 1), 'min' => $v[0], 'max' => $v[$n - 1]]);
            foreach ([['0-2 j', 0, 2], ['3-6 j', 3, 6], ['7-13 j', 7, 13], ['14-20 j', 14, 20], ['21+ j', 21, PHP_INT_MAX]] as [$lab, $lo, $hi]) {
                $k = count(array_filter($v, fn($x) => $x >= $lo && $x <= $hi)); $res['bins'][] = ['label' => $lab, 'cell' => self::cell($k, $n)];
            }
        }
        return $res;
    }

    private function chronology(array $all): array {
        $weeks = [];
        foreach ($all as $r) { if ($r['c']['onset']) { $d = new \DateTimeImmutable($r['c']['onset']); $w = $d->format('o-\WW'); $weeks[$w] = ($weeks[$w] ?? 0) + 1; } }
        ksort($weeks); $curve = [];
        foreach ($weeks as $w => $k) { $curve[] = ['week' => $w, 'k' => $k, 'sup' => false]; }
        return [
            'onset_notif' => $this->delay($all, fn($c) => $this->days($c['onset'], $c['date'])),
            'onset_rash' => $this->delay($all, fn($c) => $this->days($c['onset'], $c['rash_date'])),
            'onset_sample' => $this->delay($all, fn($c) => $this->days($c['onset'], $c['prelev_date'])),
            'notif_diag' => $this->delay($all, fn($c) => $this->days($c['date'], $c['diag_date'])),
            'onset_curve' => $curve,
            'rule' => 'Délais négatifs ou > ' . self::MAX_DELAY . ' jours exclus des statistiques et comptés séparément (probables erreurs de saisie).',
        ];
    }

    private function lesions(array $desc): array {
        $nD = count($desc); $loc = []; $typ = [];
        foreach ($this->ids(fn($s) => !empty($s['lesion_loc'])) as $id) { $loc[] = ['label' => $this->byId[$id]['label'], 'intime' => !empty($this->byId[$id]['intime']), 'cell' => self::cell($this->countPresent($id, $desc), $nD)]; }
        foreach ($this->ids(fn($s) => !empty($s['lesion_type'])) as $id) { $typ[] = ['label' => $this->byId[$id]['label'], 'cell' => self::cell($this->countPresent($id, $desc), $nD)]; }
        $withLoc = 0; $multi = 0; $locIds = $this->ids(fn($s) => !empty($s['lesion_loc']));
        foreach ($desc as $r) { $c = count(array_filter($locIds, fn($id) => isset($r['pres'][$id]))); if ($c >= 1) { $withLoc++; } if ($c >= 2) { $multi++; } }
        return ['locations' => $loc, 'types' => $typ, 'with_location' => self::cell($withLoc, $nD), 'multi_site' => self::cell($multi, $nD),
                'note' => 'Le nombre de lésions n\'est pas disponible dans le Sheet : seules la présence, la localisation et le type cités dans le texte clinique sont analysés.'];
    }

    private function severity(array $all, array $desc): array {
        $n = count($all);
        $ind = ['hosp' => ['Hospitalisation', fn($c) => $c['hospitalised']], 'icu' => ['Prise en charge intensive', fn($c) => $c['icu']], 'death' => ['Décès', fn($c) => $c['outcome'] === 'deceased']];
        $out = ['overall' => [], 'by_hiv' => [], 'by_age' => [], 'complications' => []];
        $strata = [['by_hiv', 'hiv', ['Positif', 'Négatif', 'Non renseigné']], ['by_age', 'age_group', MpoxDataset::AGE_GROUPS]];
        foreach ($ind as $key => [$lab, $fn]) {
            $k = count(array_filter($all, fn($r) => $fn($r['c']))); $out['overall'][] = ['label' => $lab, 'cell' => self::cell($k, $n)];
            foreach ($strata as [$name, $field, $vals]) {
                foreach ($vals as $v) {
                    $sub = array_filter($all, fn($r) => $r['c'][$field] === $v);
                    $out[$name][] = ['indicator' => $lab, 'stratum' => $v, 'cell' => self::cell(count(array_filter($sub, fn($r) => $fn($r['c']))), count($sub))];
                }
            }
        }
        foreach ($this->ids(fn($s) => !empty($s['complication'])) as $id) { $out['complications'][] = ['label' => $this->byId[$id]['label'], 'cell' => self::cell($this->countPresent($id, $desc), count($desc))]; }
        $out['note'] = 'Dénominateur : tous les dossiers filtrés (le Sheet ne distingue pas « Non » de « non renseigné » pour hospitalisation / décès). Complications : mentions dans le texte clinique, dénominateur = dossiers avec description. Aucun score de gravité n\'est calculé (non validé).';
        return $out;
    }

    /** Agrégats par district uniquement (clé stable), aucune donnée individuelle ; districts à n < 5 masqués. */
    private function map(array $all, string $sym): array {
        if (!isset($this->byId[$sym]) || !empty($this->byId[$sym]['intime'])) { $sym = 'eruption'; }
        $agg = [];
        foreach ($all as $r) {
            if (!$r['desc'] || $r['c']['district_key'] === '') { continue; }
            $k = $r['c']['district_key']; $agg[$k] ??= ['name' => $r['c']['district'], 'key' => $k, 'n' => 0, 'k' => 0];
            $agg[$k]['n']++; if (isset($r['pres'][$sym])) { $agg[$k]['k']++; }
        }
        $out = [];
        foreach ($agg as $a) { $cell = self::cell($a['k'], $a['n']); $out[] = ['key' => $a['key'], 'name' => $a['name'], 'n' => $cell['n'], 'k' => $cell['k'], 'pct' => $cell['pct'], 'sup' => $cell['sup']]; }
        usort($out, fn($a, $b) => strcmp($a['name'], $b['name']));
        return ['symptom' => $sym, 'label' => $this->byId[$sym]['label'], 'districts' => $out];
    }

    private function quality(array $all): array {
        $n = count($all); $f = fn(callable $p) => count(array_filter($all, $p));
        $noMatch = $f(fn($r) => $r['desc'] && !$r['pres'] && !$r['abs']);
        $items = [
            ['Description clinique absente (texte vide / « ND »)', $f(fn($r) => !$r['desc'])],
            ['Texte clinique sans aucun signe reconnu par le dictionnaire', $noMatch],
            ['Date de début des signes manquante', $f(fn($r) => $r['c']['onset'] === null)],
            ['Date d\'apparition des éruptions manquante', $f(fn($r) => $r['c']['rash_date'] === null)],
            ['Date de prélèvement manquante', $f(fn($r) => $r['c']['prelev_date'] === null)],
            ['Début des signes postérieur à la notification', $f(fn($r) => ($d = $this->days($r['c']['onset'], $r['c']['date'])) !== null && $d < 0)],
            ['Délai début → notification > ' . self::MAX_DELAY . ' jours', $f(fn($r) => ($d = $this->days($r['c']['onset'], $r['c']['date'])) !== null && $d > self::MAX_DELAY)],
            ['Âge non renseigné', $f(fn($r) => $r['c']['age'] === null)],
            ['Sexe non renseigné', $f(fn($r) => $r['c']['sex'] === 'U')],
            ['District non renseigné', $f(fn($r) => $r['c']['district'] === 'Non renseigné')],
            ['Statut VIH non renseigné', $f(fn($r) => $r['c']['hiv'] === 'Non renseigné')],
        ];
        $out = []; foreach ($items as [$lab, $k]) { $out[] = ['label' => $lab, 'k' => $k, 'n' => $n, 'pct' => $n ? round($k / $n * 100, 1) : null]; }
        return ['items' => $out, 'note' => 'Les chiffres de qualité sont des comptes de contrôle (non soumis à la suppression des petites cellules) ; ils ne contiennent aucune donnée individuelle.'];
    }

    // ── export CSV (agrégats uniquement) ────────────────────────────────────
    public static function csv(array $res, string $section, array $filters, string $user): string {
        $o = fopen('php://temp', 'w+'); $cm = static fn(array $r) => fwrite($o, str_replace(["\r", "\n"], ' ', $r[0]) . "\n");   // lignes de commentaire brutes (non quotées)
        $w = fn(array $r) => fputcsv($o, array_map(static fn($v) => is_string($v) && $v !== '' && strpos('=+-@', $v[0]) !== false && $v[0] !== '#' ? "'" . $v : $v, $r), ';', '"', '');
        $cm(['# DVSSER — Symptômes & profil clinique — section : ' . $section]);
        $cm(['# Généré le ' . date('Y-m-d H:i') . ' par ' . $user]);
        $cm(['# Filtres : ' . (json_encode($filters, JSON_UNESCAPED_UNICODE) ?: '{}')]);
        $cm(['# AVERTISSEMENT : analyse descriptive de surveillance, non diagnostique. Fréquences = mentions dans le texte libre (borne basse). Valeurs réelles affichées. Aucune donnée nominative.']);
        $c = fn(array $x) => $x['sup'] ? '' : (string) $x['k'];
        $p = fn(array $x) => $x['sup'] ? '' : str_replace('.', ',', (string) $x['pct']);
        $ci = fn(array $x) => $x['sup'] ? '' : str_replace('.', ',', $x['lo'] . ' – ' . $x['hi']);
        switch ($section) {
            case 'frequency':
                $w(['Signe', 'Catégorie', 'n', 'Dénominateur', '%', 'IC95%', 'Négation explicite (n)']);
                foreach ($res['frequency'] as $f) { $w([$f['label'], $f['cat'], $c($f['cell']), $f['cell']['n'] ?? '', $p($f['cell']), $ci($f['cell']), $f['explicit_absent']]); }
                break;
            case 'assoc':
                $w(['Signe A', 'Signe B', 'n (A et B)', 'Dénominateur', '%', 'IC95%', 'Jaccard']);
                foreach ($res['assoc']['pairs'] as $a) { $w([$a['a'], $a['b'], $c($a['cell']), $a['cell']['n'] ?? '', $p($a['cell']), $ci($a['cell']), str_replace('.', ',', (string) $a['jaccard'])]); }
                break;
            case 'chrono':
                $w(['Délai', 'n valides', 'Manquants', 'Négatifs exclus', '> ' . self::MAX_DELAY . ' j exclus', 'Médiane', 'Q1', 'Q3', 'Min', 'Max']);
                foreach (['onset_notif' => 'Début signes → notification', 'onset_rash' => 'Début signes → éruption', 'onset_sample' => 'Début signes → prélèvement', 'notif_diag' => 'Notification → diagnostic'] as $k => $lab) {
                    $d = $res['chrono'][$k]; $w([$lab, $d['n_valid'], $d['n_missing'], $d['n_negative'], $d['n_over'], $d['median'] ?? '', $d['p25'] ?? '', $d['p75'] ?? '', $d['min'] ?? '', $d['max'] ?? '']);
                }
                break;
            case 'lesions':
                $w(['Élément', 'n', 'Dénominateur', '%', 'IC95%']);
                foreach (array_merge($res['lesions']['locations'], $res['lesions']['types']) as $l) { $w([$l['label'], $c($l['cell']), $l['cell']['n'] ?? '', $p($l['cell']), $ci($l['cell'])]); }
                break;
            case 'severity':
                $w(['Indicateur', 'Strate', 'n', 'Dénominateur', '%', 'IC95%']);
                foreach ($res['severity']['overall'] as $s) { $w([$s['label'], 'Tous', $c($s['cell']), $s['cell']['n'] ?? '', $p($s['cell']), $ci($s['cell'])]); }
                foreach (array_merge($res['severity']['by_hiv'], $res['severity']['by_age']) as $s) { $w([$s['indicator'], $s['stratum'], $c($s['cell']), $s['cell']['n'] ?? '', $p($s['cell']), $ci($s['cell'])]); }
                break;
            case 'map':
                $w(['District', 'Signe : ' . $res['map']['label'], 'n', 'Dénominateur', '%']);
                foreach ($res['map']['districts'] as $d) { $w([$d['name'], $res['map']['label'], $d['k'] ?? '', $d['n'] ?? '', $d['sup'] ? '' : str_replace('.', ',', (string) $d['pct'])]); }
                break;
            case 'quality':
                $w(['Contrôle', 'n', 'Dossiers', '%']);
                foreach ($res['quality']['items'] as $q) { $w([$q['label'], $q['k'], $q['n'], str_replace('.', ',', (string) $q['pct'])]); }
                break;
            default: return '';
        }
        rewind($o); return "\xEF\xBB\xBF" . stream_get_contents($o);
    }
}
