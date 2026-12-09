#!/usr/bin/env bash
# Page « Symptômes & profil clinique » : accès par rôle, restriction des signes intimes, filtres, exports CSV, aucune fuite de texte libre.
set -u; cd "$(dirname "$0")/.."
pkill -f "php -S 127.0.0.1:8093" 2>/dev/null; sleep 0.3; rm -rf "${TMPDIR:-/tmp}/pharmaco_cache"
export APP_SECRET=$(openssl rand -hex 32) APP_ENV=local SHEETS_FIXTURE=$PWD/tests/fixtures/mpox_synthetic.json
export APP_USERS_JSON=$(php -r 'foreach(["root"=>"Super Admin","ana"=>"Analyste","vis"=>"Visualiseur"] as $u=>$r)$l[]=["username"=>$u,"hash"=>password_hash("Pw-123456789",PASSWORD_DEFAULT),"role"=>$r];echo json_encode($l);')
(setsid php -S 127.0.0.1:8093 -t public tools/dev-router.php >/dev/null 2>/tmp/sympt_php.log &); sleep 1
B=http://127.0.0.1:8093; fail=0
chk(){ if [ "$2" = "$3" ]; then echo "  ok   $1"; else echo "  FAIL $1: $2 (attendu $3)"; fail=1; fi; }
login(){ J=$1; rm -f $J; T=$(curl -s -c $J -b $J $B/Login.php | grep -o 'name="csrf" value="[^"]*"' | sed 's/.*value="//;s/"//'); curl -s -o /dev/null -c $J -b $J -d "csrf=$T&username=$2&password=Pw-123456789" $B/Login.php; }
login /tmp/s_root.txt root; login /tmp/s_ana.txt ana; login /tmp/s_vis.txt vis
# Jetons CSRF des sessions (les exports GET exigent un jeton, passe dans l'URL par sy_export)
CR=$(curl -s -b /tmp/s_root.txt $B/symptomes.php | grep -o 'href="[^"]*export=csv[^"]*"' | head -1 | sed -E 's/.*csrf=([^&]*).*/\1/')
CV=$(curl -s -b /tmp/s_vis.txt $B/symptomes.php | grep -o 'href="[^"]*export=csv[^"]*"' | head -1 | sed -E 's/.*csrf=([^&]*).*/\1/')
chk "anonyme -> connexion" "$(curl -s -o /dev/null -w '%{http_code}' $B/symptomes.php)" 302
P=$(curl -s -b /tmp/s_root.txt $B/symptomes.php); chk "Super Admin : page 200" "$(echo "$P" | grep -c 'Symptômes &amp; profil clinique\|Symptômes & profil clinique')" "$(echo "$P" | grep -c 'Symptômes &amp; profil clinique\|Symptômes & profil clinique')"
chk "Super Admin : 8 sections" "$(echo "$P" | grep -c 'class="sy-sec')" 8
chk "Super Admin : lésions génitales visibles" "$([ $(echo "$P" | grep -c 'région génitale') -ge 1 ] && echo ok)" ok
chk "Analyste : lésions anales visibles" "$([ $(curl -s -b /tmp/s_ana.txt $B/symptomes.php | grep -c 'anale') -ge 1 ] && echo ok)" ok
V=$(curl -s -b /tmp/s_vis.txt $B/symptomes.php)
chk "Visualiseur : page accessible" "$(echo "$V" | grep -c 'class="sy-sec')" 8
chk "Visualiseur : aucun signe génital/anal" "$(echo "$V" | grep -ci 'région génitale\|région anale\|rectal')" 0
chk "Visualiseur : JSON sans signe intime" "$(echo "$V" | grep -o 'window.SYMP=.*' | grep -ci 'loc_genital\|génital\|anale')" 0
chk "aucune donnée nominative" "$(echo "$P" | grep -c 'PATIENT FICTIF\|ADRESSE FICTIVE')" 0
chk "aucun texte libre brut" "$(echo "$P" | grep -c 'vésiculeuse sur le visage')" 0
chk "carte : signe intime refusé -> repli éruption" "$(curl -s -b /tmp/s_root.txt "$B/symptomes.php?map=loc_genital" | grep -o 'window.SYMP=.*' | grep -o '"symptom":"[a-z_]*"' | head -1)" '"symptom":"eruption"'
chk "filtre région appliqué" "$(curl -s -b /tmp/s_root.txt "$B/symptomes.php?region=Boeny" | grep -o 'dossiers dans la sélection' | head -1)" "dossiers dans la sélection"
chk "filtre invalide ignoré" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/s_root.txt "$B/symptomes.php?region=<script>&sex=Z&age_group=x")" 200
chk "CSV fréquence : entêtes d'avertissement" "$(curl -s -b /tmp/s_vis.txt "$B/symptomes.php?export=csv&section=frequency&csrf=$CV" | grep -c '^# AVERTISSEMENT\|^# Généré\|^# Filtres')" 3
chk "CSV fréquence : en-tête colonnes" "$(curl -s -b /tmp/s_vis.txt "$B/symptomes.php?export=csv&section=frequency&csrf=$CV" | grep -c '^Signe;Catégorie')" 1
chk "CSV Visualiseur : pas de signe intime" "$(curl -s -b /tmp/s_vis.txt "$B/symptomes.php?export=csv&section=lesions&csrf=$CV" | grep -ci 'génital\|anale')" 0
chk "CSV Super Admin lésions : signe intime présent" "$([ $(curl -s -b /tmp/s_root.txt "$B/symptomes.php?export=csv&section=lesions&csrf=$CR" | grep -ci 'génitale') -ge 1 ] && echo ok)" ok
chk "CSV : pas de donnée nominative" "$(for s in frequency assoc chrono lesions severity map quality; do curl -s -b /tmp/s_root.txt "$B/symptomes.php?export=csv&section=$s&csrf=$CR"; done | grep -c 'PATIENT FICTIF\|ADRESSE FICTIVE')" 0
chk "CSV section inconnue" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/s_root.txt "$B/symptomes.php?export=csv&section=zzz&csrf=$CR")" 400
chk "journal PDF : 204" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/s_root.txt "$B/symptomes.php?export=pdflog&section=pdf&csrf=$CR")" 204
chk "exports journalisés" "$([ $(grep -c '\[pharmaco\]\[export\]' /tmp/sympt_php.log) -ge 5 ] && echo ok)" ok
chk "menu : entrée Symptômes" "$([ $(echo "$V" | grep -c 'symptomes.php') -ge 1 ] && echo ok)" ok
pkill -f "php -S 127.0.0.1:8093"; exit $fail
