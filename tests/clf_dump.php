<?php
// php tests/clf_dump.php <issue> [fixture|synth:<graine>:<n>] [région] -> JSON (avec matrice de débogage)
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Sheets\FixtureSheetsSource; use Pharmaco\Services\{MpoxDataset, SymptomAnalytics, ClassifierService};
$src = $argv[2] ?? 'fixture'; $min = 30;
if (str_starts_with($src, 'synth:')) {       // données simulées à partir d'un vrai modèle logistique (vérité connue)
    [, $seed, $n] = explode(':', $src); mt_srand((int) $seed); $rows = [];
    $groups = ['<1 an', '1-4 ans', '5-14 ans', '15-49 ans', '50+ ans']; $ids = ['eruption', 'fievre', 'prurit', 'adenopathie', 'cephalee', 'toux', 'diarrhee'];
    $syms = array_combine($ids, array_map('ucfirst', $ids)); $u = fn() => mt_rand(1, 999999) / 1000000;
    for ($i = 0; $i < (int) $n; $i++) {
        $g = $groups[min(4, (int) floor(-log($u()) * 1.3))]; $age = ['<1 an' => 0, '1-4 ans' => 3, '5-14 ans' => 9, '15-49 ans' => 28, '50+ ans' => 60][$g];
        $sex = $u() < 0.45 ? 'F' : 'M'; $hiv = $u() < 0.1 ? 'Positif' : ($u() < 0.5 ? 'Négatif' : 'Non renseigné'); $vac = $u() < 0.2 ? 'yes' : ($u() < 0.5 ? 'no' : 'unknown');
        $desc = $u() < 0.8; $pres = []; if ($desc) { foreach ($ids as $k => $id) { if ($u() < 0.6 - $k * 0.07) { $pres[$id] = 0; } } }
        $z = -2.2 + ($g === '50+ ans' ? 0.9 : ($g === '<1 an' ? 0.6 : 0)) + ($hiv === 'Positif' ? 1.2 : 0) + (isset($pres['fievre']) ? 0.7 : 0) - (isset($pres['prurit']) ? 0.5 : 0) + ($vac === 'yes' ? -0.6 : 0);
        $ev = $u() < 1 / (1 + exp(-$z));
        $rows[] = ['c' => ['age' => $age, 'age_group' => $g, 'sex' => $sex, 'hiv' => $hiv, 'vaccinated' => $vac, 'hospitalised' => $ev, 'outcome' => 'unknown', 'status' => 'confirmed'], 'desc' => $desc, 'pres' => $pres];
    }
    $symptoms = $syms;
} else {
    $ds = MpoxDataset::load(new FixtureSheetsSource(__DIR__ . '/fixtures/mpox_synthetic.json')); $min = 10;
    if (($argv[3] ?? '') !== '') { $ds = $ds->filter(['region' => $argv[3]]); }
    $svc = new SymptomAnalytics($ds, false); $rows = $svc->statRows(); $symptoms = $svc->statSymptoms();
}
$t = microtime(true); $r = ClassifierService::run($rows, $symptoms, $argv[1], true, $min); $r['sec'] = microtime(true) - $t;
echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
