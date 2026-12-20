#!/usr/bin/env bash
# Page « Prévisions & ML » + service /ml/* (api/ml.php) : accès, blocs JSON, cache, exports CSV, entrées invalides, aucune fuite.
set -u; cd "$(dirname "$0")/.."
pkill -f "php -S 127.0.0.1:8097" 2>/dev/null; sleep 0.3; rm -rf "${TMPDIR:-/tmp}/pharmaco_cache"
export APP_SECRET=$(openssl rand -hex 32) APP_ENV=local SHEETS_FIXTURE=${SHEETS_FIXTURE:-$PWD/tests/fixtures/mpox_synthetic.json}
export APP_USERS_JSON=$(php -r 'foreach(["root"=>"Super Admin","vis"=>"Visualiseur"] as $u=>$r)$l[]=["username"=>$u,"hash"=>password_hash("Pw-123456789",PASSWORD_DEFAULT),"role"=>$r];echo json_encode($l);')
(setsid php -S 127.0.0.1:8097 -t public tools/dev-router.php >/dev/null 2>/tmp/ml_php.log &); sleep 1
B=http://127.0.0.1:8097; fail=0
chk(){ if [ "$2" = "$3" ]; then echo "  ok   $1"; else echo "  FAIL $1: $2 (attendu $3)"; fail=1; fi; }
login(){ J=$1; rm -f $J; T=$(curl -s -c $J -b $J $B/Login.php | grep -o 'name="csrf" value="[^"]*"' | sed 's/.*value="//;s/"//'); curl -s -o /dev/null -c $J -b $J -d "csrf=$T&username=$2&password=Pw-123456789" $B/Login.php; }
login /tmp/m_root.txt root; login /tmp/m_vis.txt vis
js(){ python3 -c "import sys,json;d=json.load(sys.stdin);print($1)" 2>/dev/null; }
chk "anonyme -> connexion (page)" "$(curl -s -o /dev/null -w '%{http_code}' $B/previsions.php)" 302
chk "anonyme -> 401 (service)" "$(curl -s -o /dev/null -w '%{http_code}' $B/ml/forecast)" 401
chk "Super Admin : page 200" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt $B/previsions.php)" 200
chk "Visualiseur : page 200" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_vis.txt $B/previsions.php)" 200
P=$(curl -s -b /tmp/m_root.txt "$B/previsions.php")
chk "page légère : 4 conteneurs asynchrones" "$(echo "$P" | grep -c 'data-part=')" 4
chk "page légère : aucun calcul embarqué" "$(echo "$P" | grep -c 'id="cFc"\|id="cReg"\|id="cRoc"')" 0
chk "page : pas de texte explicatif" "$(echo "$P" | grep -c 'ml-how\|Limites à garder')" 0
chk "menu : entrée prévisions" "$([ $(echo "$P" | grep -c 'href="previsions.php"') -ge 1 ] && echo ok)" ok
chk "aucune erreur PHP (page)" "$(echo "$P" | grep -ci 'fatal error\|warning:\|notice:\|deprecated:')" 0
for part in forecast hotspots regression; do
  R=$(curl -s -b /tmp/m_root.txt "$B/ml/$part"); chk "service $part : html non vide" "$(echo "$R" | js "int(len(d['html'])>100)")" 1
  chk "service $part : pas d'erreur PHP" "$(echo "$R" | grep -ci 'fatal error\|warning:\|notice:\|deprecated:')" 0; done
chk "forecast : graphique" "$(curl -s -b /tmp/m_root.txt "$B/ml/forecast" | js "int('id=\\\"cFc\\\"' in d['html'])")" 1
chk "regression : graphique + délai" "$(curl -s -b /tmp/m_root.txt "$B/ml/regression" | js "int('cReg' in d['html'] and 'cDlObs' in d['html'])")" 1
chk "2e appel : servi depuis le cache" "$(curl -s -b /tmp/m_root.txt "$B/ml/forecast" | js "int(d['cached'])")" 1
chk "models « cache seul » : rien calculé" "$(curl -s -b /tmp/m_root.txt "$B/ml/models?cached=1&out=confirmed" | js "int(d['cached'])")" 0
M=$(curl -s -b /tmp/m_root.txt "$B/ml/models?out=confirmed")
chk "models : AUC ou refus explicite" "$(echo "$M" | js "int('AUC' in d['html'] or 'non ajust' in d['html'])")" 1
chk "models : aucune erreur PHP" "$(echo "$M" | grep -ci 'fatal error\|warning:\|notice:\|deprecated:')" 0
chk "models « cache seul » après calcul" "$(curl -s -b /tmp/m_root.txt "$B/ml/models?cached=1&out=confirmed" | js "int(d['cached'])")" 1
chk "Visualiseur : service 200" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_vis.txt $B/ml/forecast)" 200
ALL=$(curl -s -b /tmp/m_root.txt "$B/ml/hotspots" | js "d['meta']['n']"); MAXD=$(curl -s -b /tmp/m_root.txt "$B/ml/hotspots" | js "d['meta']['to']")
chk "méta : tous les dossiers sans filtre" "$([ "$ALL" -gt 0 ] && echo ok)" ok
NARROW=$(curl -s -b /tmp/m_root.txt "$B/ml/hotspots?from=$MAXD" | js "d['meta']['n']")
chk "période : moins de dossiers sur une période courte" "$([ "$NARROW" -lt "$ALL" ] && [ "$NARROW" -ge 0 ] && echo ok)" ok
ORD=$(curl -s -b /tmp/m_root.txt "$B/ml/hotspots?from=2000-01-01&to=2099-01-01" | js "d['meta']['n']")
chk "période large : dossiers datés seulement" "$([ "$ORD" -le "$ALL" ] && [ "$ORD" -gt 0 ] && echo ok)" ok
chk "période : dates inversées échangées" "$(curl -s -b /tmp/m_root.txt "$B/ml/hotspots?from=2099-01-01&to=2000-01-01" | js "d['meta']['n']")" "$ORD"
chk "période : bloc régression suit le filtre" "$(curl -s -b /tmp/m_root.txt "$B/ml/regression?from=$MAXD" | js "d['meta']['n']")" "$NARROW"
chk "page : barre de période" "$(echo "$P" | grep -c 'id="mlPeriod"')" 1
chk "bloc inconnu : 404" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt $B/ml/zzz)" 404
chk "POST refusé : 405" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt -X POST $B/ml/forecast)" 405
chk "requête inter-sites refusée" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt -H 'Sec-Fetch-Site: cross-site' $B/ml/forecast)" 403
chk "entrées invalides ignorées" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt "$B/ml/regression?h=99&trim=9&base=<x>&out=zz&region=<script>&reg_n=99&dl=<x>&trees=9999")" 200
chk "XSS : filtre non reflété" "$(curl -s -b /tmp/m_root.txt "$B/ml/forecast?region=%3Cscript%3Ealert(1)%3C/script%3E" | grep -c '<script>alert')" 0
F=$(curl -s -b /tmp/m_root.txt "$B/ml/export?section=forecast" | sed 's/^\xEF\xBB\xBF//')
chk "CSV prévision : en-tête" "$(echo "$F" | grep -c '^semaine;type;valeur')" 1
chk "CSV prévision : lignes prévues" "$([ $(echo "$F" | grep -c ';\"\?prévu') -ge 1 ] && echo ok)" ok
H=$(curl -s -b /tmp/m_root.txt "$B/ml/export?section=hotspots" | sed 's/^\xEF\xBB\xBF//'); chk "CSV districts : en-tête" "$(echo "$H" | grep -c '^district;region;cas_recents')" 1
R=$(curl -s -b /tmp/m_root.txt "$B/ml/export?section=regression&dl=log" | sed 's/^\xEF\xBB\xBF//')
chk "CSV régression : en-tête" "$(echo "$R" | grep -c '^modele;variable;coefficient')" 1
chk "CSV régression : tendance" "$(echo "$R" | grep -c '^"\?tendance hebdomadaire"\?;')" 2
C=$(curl -s -b /tmp/m_root.txt "$B/ml/export?section=model&out=confirmed" | sed 's/^\xEF\xBB\xBF//'); chk "CSV modèle : en-tête" "$(echo "$C" | grep -c '^variable;OR;')" 1
chk "CSV forêt : en-tête" "$(curl -s -b /tmp/m_root.txt "$B/ml/export?section=forest&out=confirmed" | sed 's/^\xEF\xBB\xBF//' | grep -c '^variable;importance_permutation')" 1
chk "export section inconnue : 400" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt "$B/ml/export?section=zz")" 400
chk "CSV Visualiseur : pas de signe intime" "$(curl -s -b /tmp/m_vis.txt "$B/ml/export?section=model&out=hosp" | grep -ci 'génital\|anale')" 0
chk "CSV forêt Visualiseur : pas de signe intime" "$(curl -s -b /tmp/m_vis.txt "$B/ml/export?section=forest&out=hosp" | grep -ci 'génital\|anale')" 0
chk "modèles Visualiseur : pas de signe intime" "$(curl -s -b /tmp/m_vis.txt "$B/ml/models?out=hosp" | grep -ci 'génital\|anale')" 0
chk "aucun champ nominatif en sortie" "$(echo "$P$M$F$H$C$R" | grep -ci 'téléphone\|telephone\|nom_patient\|date de naissance')" 0
chk "fichier interne masqué" "$(curl -s -o /dev/null -w '%{http_code}' -b /tmp/m_root.txt $B/_prev_forecast.php)" 404
pkill -f "php -S 127.0.0.1:8097"; rm -f /tmp/m_root.txt /tmp/m_vis.txt
[ $fail -eq 0 ] && echo "TOUT OK" || echo "ÉCHEC"; exit $fail
