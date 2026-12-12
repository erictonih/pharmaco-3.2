#!/usr/bin/env bash
# Page « Prévisions & machine learning » : accès, filtres, entraînement à la demande, CSV, signes intimes, aucune fuite nominative.
set -u; cd "$(dirname "$0")/.."
pkill -f "php -S 127.0.0.1:8097" 2>/dev/null; sleep 0.3; rm -rf "${TMPDIR:-/tmp}/pharmaco_cache"
export APP_SECRET=$(openssl rand -hex 32) APP_ENV=local SHEETS_FIXTURE=$PWD/tests/fixtures/mpox_synthetic.json
export APP_USERS_JSON=$(php -r 'foreach(["root"=>"Super Admin","vis"=>"Visualiseur"] as $u=>$r)$l[]=["username"=>$u,"hash"=>password_hash("Pw-123456789",PASSWORD_DEFAULT),"role"=>$r];echo json_encode($l);')
(setsid php -S 127.0.0.1:8097 -t public tools/dev-router.php >/dev/null 2>/tmp/ml_php.log &); sleep 1
B=http://127.0.0.1:8097; fail=0
chk(){ if [ "$2" = "$3" ]; then echo "  ok   $1"; else echo "  FAIL $1: $2 (attendu $3)"; fail=1; fi; }
login(){ J=$1; rm -f $J; T=$(curl -s -c $J -b $J $B/Login.php | grep -o 'name="csrf" value="[^"]*"' | sed 's/.*value="//;s/"//'); curl -s -o /dev/null -c $J -b $J -d "csrf=$T&username=$2&password=Pw-123456789" $B/Login.php; }
login /tmp/m_root.txt root; login /tmp/m_vis.txt vis
chk "anonyme -> connexion" "$(curl -s -o /dev/null -w '%{http_code}' $B/previsions.php)" 302
chk "Super Admin : 200" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt $B/previsions.php)" 200
chk "Visualiseur : 200" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_vis.txt $B/previsions.php)" 200
P=$(curl -s -b /tmp/m_root.txt "$B/previsions.php")
chk "prévision affichée" "$(echo "$P" | grep -c 'id="cFc"')" 1
chk "districts en hausse affichés" "$(echo "$P" | grep -c 'Districts en hausse')" 1
chk "régression : graphiques présents" "$(echo "$P" | grep -c 'id="cReg"')" 1
chk "régression : section multiple" "$(echo "$P" | grep -c 'Régression linéaire multiple')" 1
chk "forêt non calculée sans demande" "$(echo "$P" | grep -c 'id="cRoc"')" 0
chk "modèle non calculé sans demande" "$(echo "$P" | grep -c 'id="cCal"')" 0
chk "menu : entrée prévisions" "$([ $(echo "$P" | grep -c 'href="previsions.php"') -ge 1 ] && echo ok)" ok
chk "aucune erreur PHP" "$(echo "$P" | grep -ci 'fatal error\|warning:\|notice:\|deprecated:')" 0
chk "entrées invalides ignorées" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt "$B/previsions.php?h=99&trim=9&base=<x>&out=zz&region=<script>&export=zz")" 200
M=$(curl -s -b /tmp/m_root.txt "$B/previsions.php?ml=1&out=confirmed")
chk "entraînement à la demande : AUC affichée" "$(echo "$M" | grep -c 'AUC hors échantillon\|Modèle non ajusté')" 1
chk "forêt : AUC hors sac ou refus explicite" "$(echo "$M" | grep -c 'Forêt non ajustée\|Forêt aléatoire (')" 1
chk "aucune erreur PHP (modèle)" "$(echo "$M" | grep -ci 'fatal error\|warning:\|notice:\|deprecated:')" 0
F=$(curl -s -b /tmp/m_root.txt "$B/previsions.php?export=forecast" | sed 's/^\xEF\xBB\xBF//')
chk "CSV prévision : en-tête" "$(echo "$F" | grep -c '^semaine;type;valeur')" 1
chk "CSV prévision : lignes prévues" "$([ $(echo "$F" | grep -c ';"\?prévu') -ge 1 ] && echo ok)" ok
H=$(curl -s -b /tmp/m_root.txt "$B/previsions.php?export=hotspots" | sed 's/^\xEF\xBB\xBF//')
chk "CSV districts : en-tête" "$(echo "$H" | grep -c '^district;region;cas_recents')" 1
C=$(curl -s -b /tmp/m_root.txt "$B/previsions.php?export=model&out=confirmed" | sed 's/^\xEF\xBB\xBF//')
chk "CSV modèle : en-tête" "$(echo "$C" | grep -c '^variable;OR;')" 1
R=$(curl -s -b /tmp/m_root.txt "$B/previsions.php?export=regression&dl=log" | sed 's/^\xEF\xBB\xBF//')
chk "CSV régression : en-tête" "$(echo "$R" | grep -c '^modele;variable;coefficient')" 1
chk "CSV régression : tendance" "$(echo "$R" | grep -c '^"\?tendance hebdomadaire"\?;')" 2
chk "CSV forêt : en-tête" "$(curl -s -b /tmp/m_root.txt "$B/previsions.php?export=forest&out=confirmed" | sed 's/^\xEF\xBB\xBF//' | grep -c '^variable;importance_permutation')" 1
chk "CSV forêt Visualiseur : pas de signe intime" "$(curl -s -b /tmp/m_vis.txt "$B/previsions.php?export=forest&out=hosp" | grep -ci 'génital\|anale')" 0
chk "entrées régression invalides ignorées" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt "$B/previsions.php?reg_n=99&dl=<x>&trees=9999")" 200
chk "CSV Visualiseur : pas de signe intime" "$(curl -s -b /tmp/m_vis.txt "$B/previsions.php?export=model&out=hosp" | grep -ci 'génital\|anale')" 0
chk "page Visualiseur (modèle) : pas de signe intime" "$(curl -s -b /tmp/m_vis.txt "$B/previsions.php?ml=1&out=hosp" | grep -ci 'génital\|anale')" 0
chk "aucun champ nominatif en sortie" "$(echo "$P$M$F$H$C" | grep -ci 'téléphone\|telephone\|nom_patient\|date de naissance')" 0
chk "page inexistante masquée" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt $B/_previsions.php)" 404
pkill -f "php -S 127.0.0.1:8097"; rm -f /tmp/m_root.txt /tmp/m_vis.txt
[ $fail -eq 0 ] && echo "TOUT OK" || echo "ÉCHEC"; exit $fail
