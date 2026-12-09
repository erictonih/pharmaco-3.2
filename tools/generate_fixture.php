<?php
/**
 * generate_fixture.php — Génère un Google Sheet fictif (fixture JSON) avec plusieurs
 * milliers de cas MPOX pour tester le tableau de bord, les cartes, les alertes,
 * les rapports SitRep et le module symptômes.
 *
 * Usage : php tools/generate_fixture.php [nb_lignes=5000] [fichier=tests/fixtures/mpox_bulk.json]
 *
 * Le format de sortie est compatible avec FixtureSheetsSource :
 * { "headers": [...], "rows": [[...], [...], ...] }
 */
declare(strict_types=1);

$nb = (int) ($argv[1] ?? 5000);
$out = $argv[2] ?? __DIR__ . '/../tests/fixtures/mpox_bulk.json';
if ($nb < 1) { $nb = 1000; }

$rng = function (int $min, int $max) use (&$rng) { return random_int($min, $max); };

$regions = [
    'Analamanga' => ['Antananarivo Renivohitra', 'Ambohidratrimo', 'Andramasina', 'Ankazobe', 'Manjakandriana', 'Antsirabe I', 'Antsirabe II'],
    'Vakinankaratra' => ['Antsirabe I', 'Antsirabe II', 'Betafo', 'Faratsiho'],
    'Itasy' => ['Miarinarivo', 'Soavinandriana', 'Ampefy'],
    'Bongolava' => ['Tsiroanomandidy', 'Fenoarivobe'],
    'Haute Matsiatra' => ['Fianarantsoa I', 'Fianarantsoa II', 'Ambalavao', 'Iakora'],
    'Amoron\'i Mania' => ['Ambositra', 'Manandriana'],
    'Vatovavy' => ['Manakara', 'Ifanadiana'],
    'Fitovinany' => ['Mananjary', 'Nosy Varika'],
    'Atsimo Atsinanana' => ['Farafangana', 'Vangaindrano'],
    'Atsinanana' => ['Toamasina I', 'Toamasina II', 'Vatomandry', 'Brickaville'],
    'Analanjirofo' => ['Maroantsetra', 'Mananara Nord', 'Fenerive Est'],
    'Alaotra Mangoro' => ['Ambatondrazaka', 'Moramanga'],
    'Boeny' => ['Mahajanga I', 'Mahajanga II', 'Mitsinjo', 'Soalala'],
    'Sofia' => ['Antsohihy', 'Boriziny', 'Mandritsara'],
    'Betsiboka' => ['Maevatanana', 'Kandreho'],
    'Melaky' => ['Maintirano', 'Besalampy'],
    'Menabe' => ['Morondava', 'Belo sur Tsiribihina'],
    'Atsimo Andrefana' => ['Toliara I', 'Toliara II', 'Morombe', 'Ampanihy'],
    'Ihorombe' => ['Ihosy'],
    'Anosy' => ['Taolagnaro', 'Amboasary Sud'],
    'Androy' => ['Ambovombe Androy', 'Tsiombe'],
    'Diana' => ['Antsiranana I', 'Antsiranana II'],
    'Sava' => ['Sambava', 'Antalaha', 'Vohemar'],
];
$flatDistricts = [];
foreach ($regions as $region => $districts) {
    foreach ($districts as $district) {
        $flatDistricts[] = ['region' => $region, 'district' => $district];
    }
}

$classifications = ['Positif' => 25, 'Suspect' => 30, 'Probable' => 20, 'Négatif' => 20, 'Trace d\'ADN' => 5];
$classifKeys = array_keys($classifications);
$classifWeights = array_values($classifications);

$evolutions = ['Bonne' => 40, 'Guéri' => 20, 'Décédé' => 5, 'En cours' => 30, 'Transféré' => 5];
$evolKeys = array_keys($evolutions);
$evolWeights = array_values($evolutions);

$sexes = ['M' => 50, 'F' => 48, 'Non renseigné' => 2];
$sexKeys = array_keys($sexes);
$sexWeights = array_values($sexes);

$hivs = ['Confirmé' => 15, 'Negatif' => 70, 'NON RENSEIGNE' => 15];
$hivKeys = array_keys($hivs);
$hivWeights = array_values($hivs);

$vaccins = ['Oui' => 30, 'Non' => 60, 'NON RENSEIGNE' => 10];
$vaccKeys = array_keys($vaccins);
$vaccWeights = array_values($vaccins);

$labos = ['IPM', 'LA2M', 'Non renseigné'];
$clades = ['Clade I', 'Clade II', 'Non renseigné'];
$statuses = ['Oui' => 70, 'Non' => 30];
$boolKeys = array_keys($statuses);
$boolWeights = array_values($statuses);

$symptomesCatalog = [
    'fièvre' => 'Fièvre',
    'éruption cutanée' => 'Éruption cutanée',
    'adénopathies' => 'Adénopathies',
    'céphalées' => 'Céphalées',
    'myalgies' => 'Myalgies',
    'asthénie' => 'Asthénie',
    'prurit' => 'Prurit',
    'toux' => 'Toux',
    'diarrhée' => 'Diarrhée',
    'douleur abdominale' => 'Douleur abdominale',
    'lésions visage' => 'Lésions au visage',
    'lésions mains' => 'Lésions aux mains',
    'lésions pieds' => 'Lésions aux pieds',
    'lésions tronc' => 'Lésions au tronc',
    'lésions génitales' => 'Lésions génitales',
    'lésions anales' => 'Lésions anales',
    'conjonctivite' => 'Conjonctivite',
    'pneumonie' => 'Pneumonie',
    'surinfection' => 'Surinfection cutanée',
];

function weightedPick(array $items, array $weights): string {
    $total = array_sum($weights);
    $r = random_int(1, $total);
    $acc = 0;
    foreach ($items as $i => $item) {
        $acc += $weights[$i];
        if ($r <= $acc) { return $item; }
    }
    return end($items);
}

function randomDate(string $from, string $to): string {
    $d1 = DateTime::createFromFormat('d/m/Y', $from);
    $d2 = DateTime::createFromFormat('d/m/Y', $to);
    if (!$d1 || !$d2) { return $from; }
    if ($d2 < $d1) { [$d1, $d2] = [$d2, $d1]; }
    $secs = $d2->getTimestamp() - $d1->getTimestamp();
    return $d1->modify('+' . random_int(0, (int) $secs) . ' seconds')->format('d/m/Y');
}

function randomDateTime(string $from, string $to): string {
    $d1 = DateTime::createFromFormat('d/m/Y H:i', $from);
    $d2 = DateTime::createFromFormat('d/m/Y H:i', $to);
    if (!$d1 || !$d2) { return $from; }
    if ($d2 < $d1) { [$d1, $d2] = [$d2, $d1]; }
    $secs = $d2->getTimestamp() - $d1->getTimestamp();
    return $d1->modify('+' . random_int(0, (int) $secs) . ' seconds')->format('d/m/Y H:i');
}

function randSymptome(): string {
    global $symptomesCatalog;
    $n = random_int(1, 4);
    $allKeys = array_keys($symptomesCatalog);
    $picked = [];
    for ($t = 0; $t < min($n, count($allKeys)); $t++) {
        $k = $allKeys[array_rand($allKeys)];
        if (!isset($picked[$k])) { $picked[$k] = true; }
    }
    $txt = array_map(fn($k) => $symptomesCatalog[$k], array_keys($picked));
    if (random_int(0, 1)) { $txt[] = 'sans ' . $symptomesCatalog[$allKeys[array_rand($allKeys)]]; }
    return implode(' ; ', $txt);
}

$headers = [
    'Cas','Date cousp','NOM PRENOMS','Adresse ','SE Date début de signes','Contact','Region','District',
    'Lieu de notification (Hopital, CSB, PFD, SDSP, autres)','Nom Commune','SE Notification','Date de notification',
    'Classification','Conclusion 1','Date de diagnostic','SE LABO','Age (année)','date de naissance','tranche_d_age',
    'Age (mois)','Sexe','Sexual Orientation (hétérosexuel, homosexuel, autre)','Fonction','Enceinte Non , Oui)',
    'Si oui, SA','Immunodeprimé(Oui, NON)','Statut VIH( confirmé, Negatif, NON RENSEIGNE)','Cellules CD4',
    'Vaccin MPOX','Si oui, Date de vaccination','Symptomes( Déf de cas)','Date de début des signes','Taux de détection',
    'Principales manifestations cliniques','Date d\'apparition des éruptions','Autres manifestation( Autre que déf de cas)',
    'IST Non VIH','Traitements reçus','Hospitalisation','PEC Intensive','Evolution','Décès oui/non','Date de décès',
    'Lien épidémiologique (Oui, Non)','Exposition','Exposition en détail','Voyage 21j (Oui, Non)',
    'Notion de voyage à Madagascar (autres zones)','Notion de voyage à l\'extérieur (régional)',
    'Contact avec un animal(chien,chat,…)','Mode de Transmission (Direct, Indirect, vertical, autre)',
    'Prélèvement (Oui ou Non)','Date de prélèvement','Laboratoire (IPM ou LA2M)','Type de prélèvement( sang, naso pharyngé, croute',
    'Remarques','Methode de test laboratoire','Autre prélèvement','Charactères génomiques','Clade','Numéro labo',
    'Commentaires','Colonne1','Statut_Import ','DHIS2_TEI_ID','OrgUnit_ID',
];

$rows = [];
$start = '01/10/2025';
$end = '30/04/2026';

for ($i = 1; $i <= $nb; $i++) {
    $loc = $flatDistricts[array_rand($flatDistricts)];
    $region = $loc['region'];
    $district = $loc['district'];
    $commune = $district . ' Centre';
    $notifDate = randomDate($start, $end);
    $notifDt = DateTime::createFromFormat('d/m/Y', $notifDate)->format('Y-m-d');
    $week = (int) DateTime::createFromFormat('!Y-m-d', $notifDt)->format('W');
    $classif = weightedPick($classifKeys, $classifWeights);
    $concl = ($classif === 'Positif') ? 'Confirmé' : (($classif === 'Négatif') ? 'Négatif' : 'En cours');
    $age = random_int(0, 80);
    $sex = weightedPick($sexKeys, $sexWeights);
    $enceinte = ($sex === 'F' && random_int(0, 100) < 20) ? 'Oui' : 'Non';
    $hiv = weightedPick($hivKeys, $hivWeights);
    $vaccin = weightedPick($vaccKeys, $vaccWeights);
    $evol = weightedPick($evolKeys, $evolWeights);
    $dead = ($evol === 'Décédé') ? 'Oui' : (random_int(0, 100) < 8 ? 'Oui' : 'Non');
    $deathDate = ($dead === 'Oui') ? randomDate($notifDate, $end) : '';
    $sampled = weightedPick($boolKeys, $boolWeights);
    $labo = ($sampled === 'Oui') ? $labos[array_rand($labos)] : '';
    $clade = ($classif === 'Positif') ? $clades[array_rand($clades)] : '';
    $prelevDate = ($sampled === 'Oui') ? randomDate($notifDate, $end) : '';
    $diagDate = ($classif !== 'Suspect') ? randomDate($notifDate, $end) : '';
    $hospit = weightedPick($boolKeys, $boolWeights);
    $icu = ($hospit === 'Oui' && random_int(0, 100) < 30) ? 'Oui' : 'Non';
    $sympt = randSymptome();
    $onsetDate = randomDate($start, $end);
    $rashDate = (random_int(0, 100) < 60) ? randomDate($onsetDate, $end) : '';
    $laboTest = ($sampled === 'Oui') ? 'PCR' : '';

    $row = [
        'PATIENT-' . str_pad((string) $i, 5, '0', STR_PAD_LEFT),
        '', // Date cousp
        'PATIENT FICTIF',
        'ADRESSE FICTIVE',
        '', // SE Date début de signes
        '', // Contact
        $region,
        $district,
        'CSB ' . $district,
        $commune,
        $week,
        $notifDate,
        $classif,
        $concl,
        $diagDate,
        $week,
        $age,
        '', // date de naissance
        $age < 1 ? '1' : '2', // tranche_d_age code
        $age < 1 ? random_int(1, 11) : '', // Age (mois)
        $sex,
        '', // Sexual Orientation
        '', // Fonction
        $enceinte,
        '', // SA
        '', // Immunodeprimé
        $hiv,
        '', // CD4
        $vaccin,
        '', // date vaccin
        $sympt,
        $onsetDate,
        '', // Taux de détection
        $sympt,
        $rashDate,
        '', // Autres manifestations
        '', // IST
        '', // Traitements
        $hospit,
        $icu,
        $evol,
        $dead,
        $deathDate,
        weightedPick($boolKeys, $boolWeights), // Lien épidémiologique
        '', // Exposition
        '', // Exposition détail
        weightedPick($boolKeys, $boolWeights), // Voyage 21j
        '', // Voyage Madagascar
        '', // Voyage extérieur
        '', // Contact animal
        '', // Mode transmission
        $sampled,
        $prelevDate,
        $labo,
        '', // Type prélèvement
        '', // Remarques
        $laboTest,
        '', // Autre prélèvement
        $clade,
        $clade,
        'LAB-' . str_pad((string) $i, 5, '0', STR_PAD_LEFT),
        '', // Commentaires
        '', // Colonne1
        '', // Statut_Import
        'TEI-' . str_pad((string) $i, 6, '0', STR_PAD_LEFT),
        'ORG-' . str_pad((string) random_int(1, 50), 3, '0', STR_PAD_LEFT),
    ];
    $rows[] = $row;
}

$payload = ['headers' => $headers, 'rows' => $rows];
$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
file_put_contents($out, $json);
echo "Généré : $out (" . number_format($nb) . " lignes, " . number_format(strlen($json)) . " octets)\n";
