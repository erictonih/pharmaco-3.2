#!/usr/bin/env bash
# Pages attribuables (cases à cocher) + abonnement ouvert à tout compte : parcours HTTP contre un faux Turso.
set -u; cd "$(dirname "$0")/.."
pkill -f "php -S 127.0.0.1:809[45]" 2>/dev/null; sleep 0.3
rm -f /tmp/fake_turso.db /tmp/fake_turso_down; rm -rf "${TMPDIR:-/tmp}/pharmaco_cache"
export APP_SECRET=$(openssl rand -hex 32) APP_ENV=local TURSO_DATABASE_URL=http://127.0.0.1:8094 TURSO_AUTH_TOKEN=test-token VIP_PRICE=50000 VIP_DAYS=30 MVOLA_NUMBER="034 00 000 00"
export SHEETS_FIXTURE=$PWD/tests/fixtures/mpox_synthetic.json
export APP_USERS_JSON=$(php -r 'echo json_encode([["username"=>"root","hash"=>password_hash("RootPassword123",PASSWORD_DEFAULT),"role"=>"Super Admin"]]);')
(setsid php -S 127.0.0.1:8094 tests/mock/fake_turso.php >/dev/null 2>&1 &)
(setsid php -S 127.0.0.1:8095 -t public tools/dev-router.php >/dev/null 2>&1 &); sleep 1
B=http://127.0.0.1:8095; fail=0; PW=MotDePasse-1234
chk(){ if [ "$2" = "$3" ]; then echo "  ok   $1"; else echo "  FAIL $1: $2 (attendu $3)"; fail=1; fi; }
code(){ curl -s -o /dev/null -w '%{http_code}' "$@"; }
loc(){ curl -s -o /dev/null -w '%{http_code} %{redirect_url}' "$@" | sed "s#http://127.0.0.1:8095##"; }
login(){ J=$1; rm -f $J; T=$(curl -s -c $J -b $J $B/Login.php | grep -o 'name="csrf" value="[^"]*"' | sed 's/.*value="//;s/"//'); curl -s -o /dev/null -c $J -b $J -d "csrf=$T&username=$2&password=$3" $B/Login.php; }
csrf(){ curl -s -b $1 $B/$2 | grep -o 'name="csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'; }
sql(){ php -r '$d=new PDO("sqlite:/tmp/fake_turso.db");'"$1"; }
login /tmp/pa.txt root RootPassword123; TA=$(csrf /tmp/pa.txt utilisateurs.php)
P=$(curl -s -b /tmp/pa.txt $B/utilisateurs.php 2>/dev/null)
mk(){ curl -s -o /dev/null -b /tmp/pa.txt -d "csrf=$TA&action=create&username=$1&role=$2&password=$PW&confirm=$PW$3" $B/utilisateurs.php; }
curl -s -b /tmp/pa.txt $B/utilisateurs.php -o /tmp/pa_form.html
chk "formulaire : cases à cocher des 7 pages" "$(grep -o 'name="pages\[\]"' /tmp/pa_form.html | wc -l | tr -d ' ')" 7
chk "formulaire : pages payantes signalées" "$(grep -o 'class="lvl lvl2" title="Module payant' /tmp/pa_form.html | wc -l | awk '{print ($1>=2)?"ok":"non"}')" ok
mk lim1 Visualiseur "&pages[]=situation&pages[]=carte"
mk none1 Analyste ""
mk prem1 Visualiseur "&pages[]=situation&pages[]=sitrep"
mk sub1 Visualiseur "&pages[]=situation"
for u in lim1 none1 prem1 sub1; do login /tmp/p_$u.txt $u $PW >/dev/null; done
chk "stockage : pages de lim1" "$(sql 'echo $d->query("SELECT pages FROM app_users WHERE username=\"lim1\"")->fetchColumn();')" "situation,carte"
chk "stockage : aucune page cochée = vide" "$(sql 'var_export($d->query("SELECT pages FROM app_users WHERE username=\"none1\"")->fetchColumn());')" "''"
chk "lim1 : situation ouverte" "$(code -b /tmp/p_lim1.txt $B/situation.php)" 200
chk "lim1 : carte ouverte" "$(code -b /tmp/p_lim1.txt $B/carte.php)" 200
chk "lim1 : symptômes refusée" "$(loc -b /tmp/p_lim1.txt $B/symptomes.php)" "302 /access_denied.php"
chk "lim1 : alertes refusée" "$(loc -b /tmp/p_lim1.txt $B/alertes.php)" "302 /access_denied.php"
chk "lim1 : sitrep refusée" "$(loc -b /tmp/p_lim1.txt $B/sitrep.php)" "302 /access_denied.php"
chk "lim1 : accueil toujours ouvert" "$(code -b /tmp/p_lim1.txt $B/index.php)" 200
chk "lim1 : menu = pages attribuées seulement" "$(curl -s -b /tmp/p_lim1.txt $B/index.php | sed -n '/dv-sidebar-section/,/<\/ul>/p' | grep -o 'href="\(situation\|carte\|symptomes\|alertes\|rapport\|sitrep\)\.php"' | tr -d '\n')" 'href="situation.php"href="carte.php"'
chk "none1 : aucune page d'analyse" "$(loc -b /tmp/p_none1.txt $B/situation.php)" "302 /access_denied.php"
chk "none1 : accueil ouvert" "$(code -b /tmp/p_none1.txt $B/index.php)" 200
chk "none1 : actualisation (rôle Analyste) non bloquée par les pages" "$(code -b /tmp/p_none1.txt -d 'back=index.php' $B/actualiser.php)" 403
chk "prem1 : module payant attribué sans abonnement" "$(code -b /tmp/p_prem1.txt $B/sitrep.php)" 200
chk "prem1 : point de situation non attribué" "$(loc -b /tmp/p_prem1.txt $B/rapport.php)" "302 /access_denied.php"
chk "admin : pages réservées au Super Admin" "$(loc -b /tmp/p_prem1.txt $B/utilisateurs.php)" "302 /access_denied.php"
chk "tout compte : page d'abonnement ouverte" "$(code -b /tmp/p_sub1.txt $B/paiement.php)" 200
chk "menu : lien S'abonner" "$(curl -s -b /tmp/p_sub1.txt $B/index.php | grep -c "S'abonner\|S&#039;abonner")" 1
# édition des pages par le Super Admin
chk "édition sans CSRF refusée" "$(code -b /tmp/pa.txt -d 'action=pages&username=lim1&pages[]=alertes' $B/utilisateurs.php)" 403
chk "édition des pages" "$(loc -b /tmp/pa.txt -d "csrf=$TA&action=pages&username=lim1&pages[]=alertes&pages[]=symptomes&pages[]=zzz" $B/utilisateurs.php)" "302 /utilisateurs.php?ok=pages"
chk "stockage : valeurs inconnues ignorées" "$(sql 'echo $d->query("SELECT pages FROM app_users WHERE username=\"lim1\"")->fetchColumn();')" "symptomes,alertes"
rm -rf "${TMPDIR:-/tmp}/pharmaco_cache"
chk "lim1 : nouvelle page ouverte après édition" "$(code -b /tmp/p_lim1.txt $B/alertes.php)" 200
chk "lim1 : ancienne page retirée" "$(loc -b /tmp/p_lim1.txt $B/situation.php)" "302 /access_denied.php"
chk "édition d'un Super Admin refusée" "$(curl -s -b /tmp/pa.txt -d "csrf=$TA&action=pages&username=root&pages[]=carte" $B/utilisateurs.php | grep -c 'configuration du serveur')" 1
# abonnement : validation par l'admin => tous les modules, quel que soit le rôle
TS=$(csrf /tmp/p_sub1.txt paiement.php)
chk "sub1 : déclaration de la référence" "$(loc -b /tmp/p_sub1.txt -d "csrf=$TS&reference=MP261204.0900.B1" $B/paiement.php)" "302 /paiement.php?ok=sent"
PID=$(sql 'echo $d->query("SELECT id FROM app_payments")->fetchColumn();')
chk "sub1 : toujours refusé avant validation" "$(loc -b /tmp/p_sub1.txt $B/sitrep.php)" "302 /access_denied.php"
curl -s -o /dev/null -b /tmp/pa.txt -d "csrf=$(csrf /tmp/pa.txt paiements.php)&action=accept&id=$PID" $B/paiements.php
sleep 6; rm -rf "${TMPDIR:-/tmp}/pharmaco_cache"
chk "sub1 abonné : sitrep ouvert" "$(code -b /tmp/p_sub1.txt $B/sitrep.php)" 200
chk "sub1 abonné : point de situation ouvert" "$(code -b /tmp/p_sub1.txt $B/rapport.php)" 200
chk "sub1 abonné : carte ouverte (non cochée)" "$(code -b /tmp/p_sub1.txt $B/carte.php)" 200
chk "sub1 abonné : menu « Mon abonnement »" "$(curl -s -b /tmp/p_sub1.txt $B/index.php | grep -c 'Mon abonnement')" 1
chk "sub1 abonné : toujours pas d'accès admin" "$(loc -b /tmp/p_sub1.txt $B/utilisateurs.php)" "302 /access_denied.php"
pkill -f "php -S 127.0.0.1:809[45]"; rm -f /tmp/pa.txt /tmp/pa_form.html /tmp/p_*.txt
[ $fail -eq 0 ] && echo "TOUT OK" || echo "ÉCHEC"; exit $fail
