#!/usr/bin/env bash
# Associations (OR, RR, p-value, IC95 %, BH, Mantel-Haenszel) : recalcul indépendant (Python + scipy) vs PHP.
set -u; cd "$(dirname "$0")/.."; export APP_ENV=local; rc=0
for a in "hosp none signs" "death none both" "confirmed none both" "hosp sex both" "death age signs" "hosp none both Boeny" "confirmed age both Analamanga"; do echo "Stats $a"; python3 tests/stats_check.py $a || rc=1; done
exit $rc
