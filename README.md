# Pharmaco / Mpox — analyse directe du Google Sheet

Aucune base de données : des **services PHP** lisent le Google Sheet (API v4, lecture seule, colonnes nominatives jamais téléchargées), calculent tous les indicateurs, et les pages de visualisation les appellent directement.

## Architecture
- `src/Sheets/` : sources de données (Google Sheets, fixture de test), cache disque + repli sur cache périmé.
- `src/Services/` : `MpoxDataset` (normalisation), `EpiAnalyticsService` (indicateurs, courbes, géographie, démographie, clinique, laboratoire), `OutbreakAlertService` (alertes Poisson par district), `DataQualityService`.
- `app/` : pages (`index`, `situation`, `carte`, `alertes`, `actualiser`), routées par `api/index.php`.
- Authentification sans état : cookie signé HMAC, rôles Super Admin / Analyste / Visualiseur, CSRF.

## Configuration
Voir `.env.example`. Générer un utilisateur : `echo 'MotDePasse' | php tools/make_user.php admin "Super Admin"`.
Partager le Sheet (lecture) avec l'e-mail du **nouveau** compte de service. Recommandé : règle de rate-limit WAF Vercel sur `/Login`.

## Point de situation (PDF / PowerPoint)
Page `rapport.php` : filtre temporel (dates + périodes prédéfinies) et aperçu des 9 diapositives du point de situation (couverture, situation du jour et cumulée, décès, courbes de notification sur la période et sur les 3 dernières semaines, tableau par région, âge/sexe et sex-ratio, carte et districts « hot spot », remerciements). Les exports sont générés dans le navigateur (PptxGenJS : objets natifs modifiables ; html2canvas + jsPDF pour le PDF) : aucune donnée ne quitte le serveur de l'application. Calculs : `src/Services/ReportService.php`.

Page `sitrep.php` : SitRep hebdomadaire au format du SitRep N°46 (identification, pastilles, tableau d’indicateurs S-2/S-1/S + cumul, points saillants rédigés automatiquement, courbe hebdomadaire, 3 cartes, âge/sexe, sex-ratio, actions de santé publique, actions prioritaires, bandeau partenaires). Structure temporelle : semaine ISO, mois ou période libre (+ début du cumul et n° du SitRep modifiables) ; les 2 périodes précédentes de même durée sont calculées automatiquement. Exports générés dans le navigateur : PDF (html2canvas + jsPDF) et Word natif (docx.js, textes et tableaux modifiables). Les indicateurs absents du Sheet (Testés PCR / GeneXpert, vaccinés dose 1, complétude) sont saisis à la main (« ND » sinon) ; les sections d’actions sont qualitatives et préremplies depuis le N°46. Calculs : `src/Services/SitRepService.php`, vérifiés par `bash tests/sitrep_test.sh` (recalcul indépendant en Python).


## Gestion des utilisateurs (Super Admin)
Page `utilisateurs.php` : liste, ajout et suppression de comptes. Les comptes sont stockés dans **Turso** (libSQL, API HTTP ; variables `TURSO_DATABASE_URL` et `TURSO_AUTH_TOKEN` fournies par l'intégration Vercel), table `app_users` créée automatiquement, mots de passe hachés (`password_hash`).
Les comptes de `APP_USERS_JSON` restent des comptes de secours (non supprimables depuis la page, utilisables même si la base est indisponible). Un compte supprimé perd l'accès en 30 s au plus. Interdits : supprimer son propre compte, le dernier Super Admin.

## Tests
`php tests/run.php` (services vs calculs Python indépendants) ; `bash tests/google_source_test.sh` (chemin Google contre un faux serveur) ; `bash tests/users_test.sh` (utilisateurs : faux Turso + parcours HTTP) ; `bash tests/report_test.sh` (point de situation, recalcul indépendant en Python).

## Pages supprimées
Modules pharmacie / base de données : récupérables dans la branche `fix/vercel-security-hardening`.

## Comptes utilisateurs (Turso, persistants)
La page `utilisateurs.php` (Super Admin) écrit dans la base distante Turso (`TURSO_DATABASE_URL`, `TURSO_AUTH_TOKEN`) : aucun stockage local éphémère n'est utilisé en production (le fichier JSON n'existe qu'avec `APP_ENV=local` + `USERS_FILE`). Chaque création est relue dans la base avant d'être confirmée, et le bouton « Tester la persistance » fait un aller-retour écriture/lecture réel. Types de compte : **Permanent**, ou **Limité** avec date/heure d'expiration (heure de Madagascar) : à l'expiration le compte perd l'accès immédiatement et est supprimé de la base à la lecture suivante. Les comptes de `APP_USERS_JSON` restent des comptes de secours permanents. Test : `bash tests/users_test.sh`.

## Module payant VIP (virement MVola, validation manuelle)
Rôle **VIP** : après connexion, un VIP sans abonnement actif n'accède qu'à `paiement.php`. Circuit sans branchement au prestataire : 1) l'utilisateur envoie le montant par MVola au numéro `MVOLA_NUMBER` ; 2) il saisit la **référence de la transaction** (et, facultatif, son numéro) ; 3) un **Super Admin** vérifie le virement dans son compte MVola puis **valide ou rejette** la transaction dans `paiements.php` ; 4) à la validation, l'abonnement est prolongé de `VIP_DAYS` jours (cumulable) et le VIP accède **immédiatement à tous les modules** (accueil, analyses, SitRep, Point de situation ; jamais à la gestion des utilisateurs). La page d'attente se met à jour seule (sondage toutes les 10 s). Sécurité : référence unique (une même référence ne peut être déclarée qu'une fois), une seule transaction en attente par compte, traitement d'une transaction une seule fois, accès refusé si la base est injoignable. SitRep et Point de situation sont réservés aux VIP abonnés et au Super Admin.
Variables : `MVOLA_NUMBER` (obligatoire, affiché aux VIP), `MVOLA_NAME` (facultatif), `VIP_PRICE` (défaut 50000), `VIP_CURRENCY` (MGA), `VIP_DAYS` (30). Tables Turso : `app_payments`, `app_subscriptions`. Tests : `bash tests/vip_test.sh`.

## Persistance des données (comptes, abonnements, transactions)
Toutes les données applicatives sont dans la base distante **Turso**, hors du déploiement : un redéploiement ou une mise à jour du site ne les touche pas (le schéma est créé/migré sans jamais supprimer : `CREATE TABLE IF NOT EXISTS`, `ALTER … ADD COLUMN`). Le disque du site (`/tmp`) ne sert qu'à du cache jetable. Variables à ne jamais supprimer : `TURSO_DATABASE_URL`, `TURSO_AUTH_TOKEN`.
Protections supplémentaires : **sauvegarde automatique quotidienne** (cron Vercel `/sauvegarde.php`, 02:00 UTC, protégée par `CRON_SECRET`, 14 instantanés conservés dans la table `app_backups`) ; page *Utilisateurs* → **Télécharger la sauvegarde** (JSON hors ligne), **Sauvegarder maintenant**, **Restaurer (fusion)** : ajoute les données manquantes sans rien supprimer ni écraser (un abonnement n'est jamais raccourci), valide strictement le fichier et fait une sauvegarde de sécurité avant d'écrire. Test : `bash tests/backup_test.sh`.

## Symptômes & profil clinique (`symptomes.php`)
Module d'analyse clinique **descriptive** (surveillance, jamais diagnostique), adapté du cahier d'intégration au Sheet (pas de MySQL).
- **Source** : colonnes texte libre « Symptomes( Déf de cas) », « Principales manifestations cliniques », « Autres manifestation… » + dates (début des signes, éruption, prélèvement). Le texte est analysé par `SymptomParser` avec le dictionnaire **`config/symptom_catalog.json`** (mots-clés sans accents, négations par clause ; modifiable sans toucher au code).
- **Règles** : dénominateur = dossiers avec description clinique ; « non mentionné » = inconnu (jamais « absent ») → % = bornes basses ; chaque % affiche n/dénominateur et un IC95 % de Wilson ; valeurs réelles affichées (aucun masquage des petits effectifs) ; délais négatifs ou > 120 j exclus et comptés ; aucun score, R(t) ni cluster (non validés).
- **Sections** : vue d'ensemble, fréquence (sexe, âge), associations (paires, profils), chronologie/délais, lésions (présence/localisation/type — le nombre de lésions n'existe pas dans le Sheet), gravité & complications, carte par district (agrégats uniquement), qualité.
- **Filtres uniformes** : période (date de notification), région, district, statut, tranche d'âge, sexe.
- **Confidentialité** : signes génitaux/anaux réservés aux rôles Super Admin et Analyste, jamais cartographiés ; aucun texte libre ni donnée nominative en sortie ; exports CSV (par section) et PDF avec filtres, date, avertissement, **journalisés** (`[pharmaco][export]` dans les logs Vercel).
- **Tests** : `tests/sympt_test.sh` (recalcul indépendant Python, 4 scénarios) et `tests/sympt_http_test.sh` (rôles, restrictions, exports).

## Pages attribuables, abonnement ouvert, taux d'attaque

- **Pages par utilisateur** : à la création d'un compte (et via « Modifier » dans la liste), le Super Admin coche les pages accessibles (analyse, carte, symptômes, alertes ; modules payants Point de situation et SitRep). Le tableau de bord est toujours accessible ; les pages d'administration restent réservées au Super Admin. Les pages sont stockées dans la colonne `pages` de `app_users` (migration automatique) et incluses dans les sauvegardes. Un compte sans valeur (créé avant cette version) garde l'accès par défaut de son rôle (pages d'analyse non payantes).
- **Abonnement ouvert à tous** : tout compte connecté (hors Super Admin) voit « S'abonner » dans le menu ; après validation du virement MVola par le Super Admin, l'abonnement actif ouvre **tous les modules** quel que soit le rôle ou les cases cochées. Un compte du rôle VIP sans abonnement reste redirigé vers le paiement.
- **Taux d'attaque** (page Analyse épidémiologique, section 3) : cas ÷ population du district × 100 000, IC95 % de Byar. Populations dans `config/district_population.json` (modifiable). Les noms de districts du Sheet (casse, « I/II », variantes) sont rattachés à cette liste ; les cas non rattachés sont comptés à part. Base de cas au choix : confirmés (défaut), confirmés + probables, tous.
- Tests : `tests/pages_test.sh`, `tests/ar_test.sh` (recalcul indépendant Python).

## Odds Ratio, p-value et page « Résultats statistiques »

- **Onglet « Odds Ratio & p-value »** (page Symptômes) : pour chaque signe, OR (IC95 %), RR, p-value, q (Benjamini-Hochberg) selon l'issue choisie (hospitalisation, décès, confirmation biologique).
- **Page `statistiques.php`** : synthèse, diagramme en forêt, tableau détaillé (risques, RR, OR, différence de risque, p, test), signes et facteurs (sexe, âge, VIH, vaccination), OR ajusté de Mantel-Haenszel (sexe ou âge), lecture automatique prudente, calculateur 2×2, guide de lecture inspiré de these-medecine.fr, export CSV agrégé.
- Méthodes : OR = (a/b)/(c/d), IC95 % de Woolf ; RR avec IC de Katz ; p : khi-deux de Pearson, ou test exact de Fisher si un effectif théorique < 5 ; correction de Haldane-Anscombe si cellule nulle (signalée). Résultats exploratoires, bruts (ou Mantel-Haenszel), jamais causaux ; « signe non mentionné » = inconnu. Le HR n'est pas calculé (pas de durée de suivi dans le Sheet).
- Tests : `tests/stats_test.sh` (recalcul indépendant avec scipy), `tests/stats_http_test.sh`.

## Cartes (fond noir, centrées sur Madagascar, taille ajustable)

Les cartes (`carte.php`, onglet Carte des Symptômes) utilisent `public/js/dvmap.js` + `public/dvmap.css` : fond CARTO sombre (`dark_all`, clé `CARTO_API_KEY`), cadrage automatique sur Madagascar, bouton « Recentrer », tailles Petite / Moyenne / Grande / Très grande, poignée de redimensionnement (souris, tactile, flèches du clavier), plein écran et, sur la carte des districts, « Pleine largeur ». La hauteur choisie est mémorisée dans le navigateur.

## Prévisions & machine learning (`previsions.php`)

Page exploratoire (clé de page `previsions`, attribuable par case à cocher), agrégats uniquement :
- **Prévision hebdomadaire** (`ForecastService`) : naïf, moyenne mobile 4 sem., SES, Holt amorti, tendance de Poisson ; choix par backtest en origine glissante (MAE sur horizons 1–4) ; intervalles 80/95 % = quantiles empiriques des erreurs du backtest ; taux de croissance et temps de doublement (Poisson quasi-dispersé).
- **Districts en hausse** (`HotspotService`) : 4 dernières semaines vs 4 précédentes, test binomial exact, correction Benjamini-Hochberg.
- **Classification** (`ClassifierService`) : régression logistique L2, validation croisée 5 plis × 3 répétitions (AUC + IC Hanley-McNeil, Brier, calibration, Youden, importance par permutation, comparaison à « âge seul »). Calcul à la demande ; refusé sous 30 événements ou 30 non-événements ; calculateur de scénario affiché seulement si l'IC95 % de l'AUC exclut 0,5.
- Tests : `tests/forecast_check.py`, `clf_check.py` (scikit-learn), `hot_check.py` (scipy), `ml_http_test.sh`.
Limites : pas de Rt ni de HR ; prévisions non officielles ; « non renseigné » ≠ « absent ».

### Régression linéaire et forêt aléatoire (ajout à `previsions.php`)
- **Régression linéaire** (`LinearModelService`, `MathStats`) : (1) tendance hebdomadaire des cas (droite, IC95 % de la droite, intervalle de prédiction, prolongement, résidus, Q-Q plot) ; (2) régression multiple du délai début des signes → notification (jours ou ln(1+j)), avec IC95 % (loi t), p, R² ajusté, F, Durbin-Watson, VIF, diagramme en forêt, observé vs prédit, résidus, Q-Q.
- **Forêt aléatoire** (`ForestService`, PHP pur) : arbres CART/Gini sur bootstrap, évaluation hors sac (AUC + IC, Brier, calibration, courbe ROC comparée à la logistique), importance par permutation OOB et MDI, dépendance partielle, arbre illustratif en SVG. Calcul à la demande.
- Tests : `tests/lm_check.py` (numpy/scipy : coefficients, t, p, IC, R², F, DW, VIF, Q-Q, lois spéciales), `tests/rf_check.py` (scikit-learn : AUC OOB comparable, arbre unique identique à `DecisionTreeClassifier`), `ml_http_test.sh` (accès, CSV, fuites).

### Service ML séparé (`api/ml.php`)
La page `previsions.php` ne calcule rien : elle affiche les filtres puis demande chaque bloc (`/ml/forecast`, `/ml/hotspots`, `/ml/regression`, `/ml/models`, `/ml/export`) à une fonction serverless distincte (`vercel.json` : `api/ml.php`, 60 s) ; les calculs lourds n'occupent donc jamais la fonction qui sert les pages. Résultats mis en cache 10 min (clé = filtres + empreinte des données). Les modèles (logistique + forêt) se lancent à la demande ; un résultat déjà en cache s'affiche automatiquement. Accès : session + page `previsions` ; GET uniquement ; requêtes inter-sites refusées.
