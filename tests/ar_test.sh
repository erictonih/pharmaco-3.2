#!/usr/bin/env bash
# Taux d'attaque par district : recalcul indépendant (Python) vs PHP, plusieurs bases de cas et filtre région.
set -u; cd "$(dirname "$0")/.."; export APP_ENV=local; rc=0
for a in "confirmed" "all" "cp" "confirmed Boeny" "all Analamanga"; do echo "Taux d'attaque $a"; python3 tests/ar_check.py $a || rc=1; done
exit $rc
