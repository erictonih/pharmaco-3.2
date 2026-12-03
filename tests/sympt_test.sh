#!/usr/bin/env bash
# Module symptômes : recalcul indépendant (Python) vs PHP, avec/sans droit « données intimes », et filtres région / sexe.
set -u; cd "$(dirname "$0")/.."; export APP_ENV=local; rc=0
for a in "0" "1" "0 Boeny" "1 Analamanga F"; do echo "Symptômes $a"; python3 tests/sympt_check.py $a || rc=1; done
exit $rc
