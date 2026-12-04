<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Export CSV (agrégats uniquement) du module « Symptômes & profil clinique ».
 * Responsabilité isolée de SymptomAnalytics : génération d'un rapport CSV par section.
 * Aucune donnée nominative : agrégats uniquement (+ avertissement + filtres journalisés côté appelant).
 */
final class SymptomReportExport
{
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
                $w(['Signe A', 'Signe B', 'n (A et B)', 'Dénominateur', '%', 'IC95%', 'Jaccard', 'Odds Ratio', 'IC95 % OR', 'P-value']);
                foreach ($res['assoc']['pairs'] as $a) { $w([$a['a'], $a['b'], $c($a['cell']), $a['cell']['n'] ?? '', $p($a['cell']), $ci($a['cell']), str_replace('.', ',', (string) $a['jaccard']), is_numeric($a['or']) ? str_replace('.', ',', (string) $a['or']) : '', (is_numeric($a['or_lo']) && is_numeric($a['or_hi'])) ? str_replace('.', ',', (string) $a['or_lo'] . ' – ' . (string) $a['or_hi']) : '', is_numeric($a['p_value']) ? str_replace('.', ',', (string) $a['p_value']) : '']); }
                break;
            case 'chrono':
                $w(['Délai', 'n valides', 'Manquants', 'Négatifs exclus', '> ' . SymptomAnalytics::MAX_DELAY . ' j exclus', 'Médiane', 'Q1', 'Q3', 'Min', 'Max']);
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
