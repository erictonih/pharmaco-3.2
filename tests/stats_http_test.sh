#!/usr/bin/env bash
# Page « Résultats statistiques » et onglet OR/p-value des symptômes : accès, signes intimes, CSV, calculateur, aucune fuite.
set -u; cd "$(dirname "$0")/.."
pkill -f "php -S 127.0.0.1:8096" 2>/dev/null; sleep 0.3; rm -rf "${TMPDIR:-/tmp}/pharmaco_cache"
export APP_SECRET=$(openssl rand -hex 32) APP_ENV=local SHEETS_FIXTURE=$PWD/tests/fixtures/mpox_synthetic.json
export APP_USERS_JSON=$(php -r 'foreach(["root"=>"Super Admin","vis"=>"Visualiseur"] as $u=>$r)$l[]=["username"=>$u,"hash"=>password_hash("Pw-123456789",PASSWORD_DEFAULT),"role"=>$r];echo json_encode($l);')
(setsid php -S 127.0.0.1:8096 -t public tools/dev-router.php >/dev/null 2>/tmp/stats_php.log &); sleep 1
B=http://127.0.0.1:8096; fail=0
chk(){ if [ "$2" = "$3" ]; then echo "  ok   $1"; else echo "  FAIL $1: $2 (attendu $3)"; fail=1; fi; }
login(){ J=$1; rm -f $J; T=$(curl -s -c $J -b $J $B/Login.php | grep -o 'name="csrf" value="[^"]*"' | sed 's/.*value="//;s/"//'); curl -s -o /dev/null -c $J -b $J -d "csrf=$T&username=$2&password=Pw-123456789" $B/Login.php; }
login /tmp/t_root.txt root; login /tmp/t_vis.txt vis
chk "anonyme -> connexion" "$(curl -s -o /dev/null -w '%{http_code}' $B/statistiques.php)" 302
R=$(curl -s -b /tmp/t_root.txt "$B/statistiques.php?out=hosp&fam=both"); V=$(curl -s -b /tmp/t_vis.txt "$B/statistiques.php?out=hosp&fam=both")
chk "Super Admin : page 200" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/t_root.txt $B/statistiques.php)" 200
chk "Visualiseur : page 200" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/t_vis.txt $B/statistiques.php)" 200
chk "tableau de résultats présent" "$([ $(echo "$R" | grep -c 'st-tbl') -ge 1 ] && echo ok)" ok
chk "diagramme en forêt branché" "$(echo "$R" | grep -c 'window.STAT_ROWS')" 1
chk "guide : lien vers la source" "$(echo "$R" | grep -c 'these-medecine.fr')" 1
chk "avertissement non causal" "$([ $(echo "$R" | grep -c 'non causales') -ge 1 ] && echo ok)" ok
chk "Visualiseur : aucun signe intime" "$(echo "$V" | grep -ci 'génital\|anale\|rectal')" 0
chk "Super Admin : signe intime présent (OR)" "$([ $(echo "$R" | grep -ci 'génital') -ge 1 ] && echo ok)" ok
chk "aucune donnée nominative" "$(echo "$R$V" | grep -c 'PATIENT FICTIF\|ADRESSE FICTIVE\|vésiculeuse sur le visage')" 0
chk "menu : entrée statistiques" "$([ $(echo "$V" | grep -c 'href="statistiques.php"') -ge 1 ] && echo ok)" ok
chk "issue invalide ignorée" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/t_root.txt "$B/statistiques.php?out=<script>&adj=zz&fam=zz&sex=Z")" 200
C=$(curl -s -b /tmp/t_root.txt "$B/statistiques.php?out=death&fam=both&adj=sex&export=csv" | sed 's/^\xEF\xBB\xBF//')
chk "CSV : en-tête d'avertissement" "$(echo "$C" | grep -c '^# AVERTISSEMENT')" 1
chk "CSV : colonnes OR / p / q" "$(echo "$C" | grep -c 'OR IC95 bas.*;p;Test;')" 1
chk "CSV : pas de donnée nominative" "$(echo "$C" | grep -c 'PATIENT FICTIF\|ADRESSE FICTIVE')" 0
chk "CSV Visualiseur : pas de signe intime" "$(curl -s -b /tmp/t_vis.txt "$B/statistiques.php?export=csv&fam=signs" | grep -ci 'génital\|anale')" 0
K=$(curl -s -b /tmp/t_root.txt "$B/statistiques.php?ta=30&tb=70&tc=15&td=85")
chk "calculateur : OR 2,43" "$(echo "$K" | grep -c '<b>OR</b> 2,43')" 1
chk "calculateur : RR 2,00" "$(echo "$K" | grep -c '<b>RR</b> 2,00')" 1
chk "calculateur : p 0,011" "$([ $(echo "$K" | grep -c '0,011') -ge 1 ] && echo ok)" ok
chk "calculateur : entrée non numérique ignorée" "$(curl -s -b /tmp/t_root.txt "$B/statistiques.php?ta=x&tb=1&tc=1&td=1" | grep -c '<b>OR</b>')" 0
S=$(curl -s -b /tmp/t_root.txt "$B/symptomes.php?so=death")
chk "symptômes : onglet OR & p-value" "$(echo "$S" | grep -c 'id="sy-stats"')" 1
chk "symptômes : CSV stats" "$(curl -s -b /tmp/t_root.txt "$B/symptomes.php?export=csv&section=stats&so=hosp" | sed 's/^\xEF\xBB\xBF//' | grep -c '^Exposition;Groupe')" 1
chk "symptômes Visualiseur : onglet sans signe intime" "$(curl -s -b /tmp/t_vis.txt "$B/symptomes.php" | sed -n '/id="sy-stats"/,/id="sy-chrono"/p' | grep -ci 'génital\|anale')" 0
pkill -f "php -S 127.0.0.1:8096"; rm -f /tmp/t_root.txt /tmp/t_vis.txt
[ $fail -eq 0 ] && echo "TOUT OK" || echo "ÉCHEC"; exit $fail
