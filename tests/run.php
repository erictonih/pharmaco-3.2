<?php
declare(strict_types=1);
// Tests des services : php tests/run.php   (aucune dépendance, aucune base, aucun réseau)
require __DIR__ . '/../src/bootstrap.php';
use Pharmaco\Sheets\FixtureSheetsSource;
use Pharmaco\Services\{MpoxDataset, EpiOverviewService, EpiTimeSeriesService, EpiGeographyService, OutbreakAlertService, DataQualityService, SymptomAnalytics, SymptomReportExport, ServiceFactory, DatasetContext};

$fails = 0; $n = 0;
function t(string $name, $got, $want): void {
    global $fails, $n; $n++;
    if ($got === $want || (is_float($got) && is_float($want) && abs($got - $want) < 1e-9)) { echo "  ok   $name\n"; return; }
    $fails++; echo "  FAIL $name : obtenu " . json_encode($got) . " / attendu " . json_encode($want) . "\n";
}
$exp = json_decode((string) file_get_contents(__DIR__ . '/fixtures/expected.json'), true);
$src = new FixtureSheetsSource(__DIR__ . '/fixtures/mpox_synthetic.json');
$ds  = (new MpoxDataset())->load($src);

echo "Contexte typé (ServiceFactory)\n";
putenv('SHEETS_FIXTURE=' . __DIR__ . '/fixtures/mpox_synthetic.json');
putenv('APP_ENV=local');
$ctx = ServiceFactory::context([]);
t('ServiceFactory::context retourne un DatasetContext', get_class($ctx), 'Pharmaco\Services\DatasetContext');
t('contexte de lecture OK (pas d’erreur)', $ctx->error, null);
t('contexte sans filtre : ds = full (même période)', $ctx->ds->firstDate(), $ds->firstDate());
t('contexte sans filtre : filtres vides', $ctx->filters, []);
t('contexte : régions distinctes chargées', count($ctx->regions) > 0, true);

echo "Normalisation\n";
t('parseDate 1/1/2026', (new MpoxDataset())->parseDate('1/1/2026'), '2026-01-01');
t('parseDate 24/12/2025', (new MpoxDataset())->parseDate('24/12/2025'), '2025-12-24');
t('parseDate ISO', (new MpoxDataset())->parseDate('2026-02-03'), '2026-02-03');
t('parseDate serial 46023', (new MpoxDataset())->parseDate('46023'), '2026-01-01');
t('parseDate invalide', (new MpoxDataset())->parseDate('31/02/2026'), null);
t('parseDate texte', (new MpoxDataset())->parseDate('pas une date'), null);
t('clé district accents', (new MpoxDataset())->key('Antananarivo-Nord'), 'antananarivonord');
t('alias Mahajanga II', (new MpoxDataset())->key('Mahajanga II'), 'mahajangarural');
t('alias Toliara 1', (new MpoxDataset())->key('Toliara 1'), 'toliaryurban');
foreach ([[0,'<1 an'],[1,'1-4 ans'],[4,'1-4 ans'],[5,'5-14 ans'],[14,'5-14 ans'],[15,'15-49 ans'],[49,'15-49 ans'],[50,'50+ ans'],[80,'50+ ans']] as [$a,$g]) { t("tranche $a ans", (new MpoxDataset())->ageGroup($a), $g); }
t('lignes lues (168 valides + 1 date illisible)', count($ds->cases), $exp['parsed_total'] + $exp['bad_rows']);
t('aucune donnée nominative dans les cas', array_key_exists('NOM PRENOMS', $ds->cases[0]) || str_contains(json_encode($ds->cases), 'FICTIF'), false);

echo "Indicateurs\n";
$ov = (new EpiOverviewService($ds))->overview();
foreach (['confirmed', 'suspect', 'probable', 'negative'] as $s) { t("statut $s", $ov['status'][$s], $exp['status'][$s]); }
t('statut unknown (ligne date illisible)', $ov['status']['unknown'], 1);
t('décès (via « Décès oui/non »)', $ov['deaths'], $exp['deaths']);
t('hospitalisés', $ov['hospitalised'], $exp['hospitalised']);
t('première date', $ov['first_date'], $exp['first']);
t('dernière date', $ov['last_date'], $exp['last']);
t('cas 7 derniers jours', $ov['trend']['current_7d'], $exp['cur7']);
t('cas 7 jours précédents', $ov['trend']['previous_7d'], $exp['prev7']);
t('districts', $ov['districts'], $exp['districts']);

echo "Séries & géographie\n";
$ts = (new EpiTimeSeriesService($ds))->timeSeries();
t('somme hebdomadaire = cas datés', array_sum($ts['weeks']['total']), $exp['parsed_total']);
t('cumul final = cas datés', end($ts['weeks']['cumulative']), $exp['parsed_total']);
t('semaines sans trous', count($ts['weeks']['labels']) >= 20, true);
$geo = (new EpiGeographyService($ds))->geography();
t('carte : clé carte mahajangaurban (alias Mahajanga I)', isset($geo['map']['mahajangaurban']), true);

echo "Alertes\n";
$al = (new OutbreakAlertService($ds))->districtAlerts();
t('référence = dernière notification', $al['reference_date'], $exp['last']);
t('foyer détecté en premier', $al['alerts'][0]['district'] ?? null, 'Mahajanga I');
t('cas récents du foyer', $al['alerts'][0]['recent'] ?? null, $exp['mahajanga_recent']);
t('niveau critique', $al['alerts'][0]['level'] ?? null, 3);
t('poisson P(X>=1 | 1) ≈ 0.632', round((new OutbreakAlertService($ds))->poissonTail(1, 1.0), 3), 0.632);
t('poisson P(X>=5 | 2) ≈ 0.053', round((new OutbreakAlertService($ds))->poissonTail(5, 2.0), 3), 0.053);

echo "Qualité\n";
$q = (new DataQualityService($ds))->report();
t('date illisible détectée', $q['fields']['date']['missing'], 1);
t('statut inconnu détecté', $q['fields']['status']['missing'], 1);

echo "Filtres\n";
$f = $ds->filter(['district' => 'Mahajanga I']);
t('filtre district', count(array_filter($f->cases, fn($c) => $c['district'] !== 'Mahajanga I')), 0);
t('filtre période', count($ds->filter(['from' => '2026-03-25'])->cases) > 0, true);

echo "Statistiques symptômes (OR / p-value)\n";
$or30 = (new SymptomAnalytics($ds))->oddsRatio(30, 20, 15, 35);
$resA = (new SymptomAnalytics($ds))->build('eruption');
t('oddsRatio(30,20,15,35) = 3,5', round($or30['or'], 2), 3.5);
t('IC95 % OR(30,20,15,35) ≈ 1,53', round($or30['lo'], 2), 1.53);
t('IC95 % OR(30,20,15,35) ≈ 8,01', round($or30['hi'], 2), 8.01);
t('fisher2x2 : association parfaite -> p ≈ 0', (new SymptomAnalytics($ds))->fisher2x2(10, 0, 0, 90) < 0.001, true);
t('fisher2x2 : pas d’association -> p > 0,05', (new SymptomAnalytics($ds))->fisher2x2(2, 8, 8, 82) > 0.05, true);
t('fisher2x2 : dégénéré -> 1', (new SymptomAnalytics($ds))->fisher2x2(10, 0, 0, 0), 1.0);
t('assoc : paire expose OR / IC95 / p-value', array_key_exists('or', $resA['assoc']['pairs'][0]) && array_key_exists('or_lo', $resA['assoc']['pairs'][0]) && array_key_exists('or_hi', $resA['assoc']['pairs'][0]) && array_key_exists('p_value', $resA['assoc']['pairs'][0]), true);
t('export CSV : en-tête section assoc (OR / p-value)', str_contains(SymptomReportExport::csv($resA, 'assoc', [], 'eric'), 'Odds Ratio') && str_contains(SymptomReportExport::csv($resA, 'assoc', [], 'eric'), 'IC95 % OR') && str_contains(SymptomReportExport::csv($resA, 'assoc', [], 'eric'), 'P-value'), true);

echo "Export CSV\n";
$resS = (new SymptomAnalytics($ds))->build('eruption');
t('export CSV : section inconnue = chaîne vide', SymptomReportExport::csv($resS, 'inconnue', [], 'eric'), '');
t('export CSV : BOM UTF-8', str_starts_with(SymptomReportExport::csv($resS, 'frequency', [], 'eric'), "\xEF\xBB\xBF"), true);
t('export CSV : en-tête section frequency', str_contains(SymptomReportExport::csv($resS, 'frequency', [], 'eric'), 'Signe;Catégorie;n;Dénominateur'), true);

echo "\n$n tests, $fails échec(s)\n";
exit($fails ? 1 : 0);
