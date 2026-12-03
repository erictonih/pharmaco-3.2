#!/usr/bin/env python3
"""Module symptômes : chiffres recalculés indépendamment (Python pur, règles réécrites) puis comparés à la sortie PHP."""
import json, sys, re, subprocess, math, datetime as dt, unicodedata
intime = sys.argv[1] if len(sys.argv) > 1 else "0"; region = sys.argv[2] if len(sys.argv) > 2 else ""; sex = sys.argv[3] if len(sys.argv) > 3 else ""
fx = json.load(open("tests/fixtures/mpox_synthetic.json")); H = fx["headers"]; ix = {h: i for i, h in enumerate(H)}
php = json.loads(subprocess.check_output(["php", "tests/sympt_dump.php", intime, region, sex], env={"APP_ENV": "local", "PATH": "/usr/bin:/usr/local/bin:/bin"}))
def norm(s): return "".join(c for c in unicodedata.normalize("NFD", s.lower()) if unicodedata.category(c) != "Mn").strip()
def pdate(s):
    m = re.match(r"^(\d{1,2})/(\d{1,2})/(\d{4})", s.strip())
    if m: return dt.date(int(m[3]), int(m[2]), int(m[1]))
    m = re.match(r"^(\d{4})-(\d{2})-(\d{2})", s.strip())
    if m: return dt.date(int(m[1]), int(m[2]), int(m[3]))
    if s.strip().isdigit(): return dt.date(1899, 12, 30) + dt.timedelta(days=int(s))
    return None
rows = []
for r in fx["rows"]:
    d = pdate(r[ix["Date de notification"]]) if r[ix["Date de notification"]] else None
    if d is None and not any(c.strip() for c in r): continue   # ligne vide ignorée ; ligne sans date valide conservée (comme le dataset)
    if region and r[ix["Region"]] != region: continue
    if sex and r[ix["Sexe"]] != sex: continue
    txt = norm(" ; ".join(r[ix[c]] for c in ["Symptomes( Déf de cas)", "Principales manifestations cliniques", "Autres manifestation( Autre que déf de cas)"] if norm(r[ix[c]]) not in ("", "na", "nd", "-", "non renseigne", "ras") or norm(r[ix[c]]) == "ras"))
    txt = ";".join(t for t in txt.split(" ; ") if t not in ("", "na", "nd", "-", "non renseigne"))
    rows.append(dict(d=d, txt=txt, onset=pdate(r[ix["Date de début des signes"]]), rash=pdate(r[ix["Date d'apparition des éruptions"]]), prel=pdate(r[ix["Date de prélèvement"]]),
                     hosp=r[ix["Hospitalisation"]].lower().startswith("oui"), dead=r[ix["Décès oui/non"]].lower().startswith("oui")))
desc = [r for r in rows if r["txt"] != ""]
def has(r, *kws): return any(k in r["txt"] for k in kws)
def wilson(k, n):
    z = 1.959964; p = k / n; den = 1 + z*z/n; c = (p + z*z/(2*n)) / den; h = z*math.sqrt(p*(1-p)/n + z*z/(4*n*n)) / den
    return round(max(0, c-h)*100, 1), round(min(1, c+h)*100, 1)
def r1(x): return math.floor(x*10 + 0.5)/10   # arrondi « half up » (comme PHP round)
def q7(v, p):
    v = sorted(v); h = (len(v)-1)*p; lo = int(h); hi = min(len(v)-1, lo+1); return v[lo] + (h-lo)*(v[hi]-v[lo])
bad = 0
def chk(name, a, b):
    global bad
    if a != b: bad += 1; print(f"  ECART {name}: php={a} indépendant={b}")
chk("n_total", php["meta"]["n_total"], len(rows)); chk("n_desc", php["meta"]["n_desc"], len(desc))
F = {f["label"]: f for f in php["frequency"]}
exp = {"Fièvre": lambda r: "fievre" in r["txt"] and "afebrile" not in r["txt"], "Adénopathies": lambda r: "adenopathie" in r["txt"], "Asthénie": lambda r: "asthenie" in r["txt"],
       "Éruption cutanée": lambda r: has(r, "eruption", "pustul", "papul", "vesicul", "bouton"), "Prurit": lambda r: "prurit" in r["txt"] and "pas de prurit" not in r["txt"], "Mal de gorge / pharyngite": lambda r: "gorge" in r["txt"]}
for lab, fn in exp.items():
    k = sum(1 for r in desc if fn(r)); c = F[lab]["cell"]
    if 0 < k < 5 or len(desc) < 5: chk(lab + " supprimée", c["sup"], True)
    else:
        chk(lab + " k", c["k"], k); chk(lab + " pct", c["pct"], round(k/len(desc)*100, 1)); chk(lab + " IC", [c["lo"], c["hi"]], list(wilson(k, len(desc))))
chk("prurit négation explicite", F["Prurit"]["explicit_absent"], sum(1 for r in desc if "pas de prurit" in r["txt"]))
# intimes : absents pour un rôle sans droit, présents sinon
labs = [l["label"] for l in php["lesions"]["locations"]]
chk("intime visible", any("génitale" in l for l in labs), intime == "1")
chk("intime fréquence absente", any("génit" in f["label"].lower() for f in php["frequency"]), False)
chk("carte sans intime", all("intim" not in o["label"] for o in php["map_options"]) and not any("génit" in o["label"].lower() or "anale" in o["label"].lower() for o in php["map_options"]), True)
# délais
for key, a, b in [("onset_notif", "onset", "d"), ("onset_rash", "onset", "rash"), ("onset_sample", "onset", "prel")]:
    v = []; neg = big = 0
    for r in rows:
        if r[a] is None or r[b] is None: continue
        x = (r[b] - r[a]).days
        if x < 0: neg += 1
        elif x > 120: big += 1
        else: v.append(x)
    d = php["chrono"][key]; chk(key + " n", d["n_valid"], len(v)); chk(key + " neg", d["n_negative"], neg); chk(key + " >120", d["n_over"], big)
    if len(v) >= 5: chk(key + " médiane", d["median"], r1(q7(v, .5))); chk(key + " Q1", d["p25"], r1(q7(v, .25))); chk(key + " Q3", d["p75"], r1(q7(v, .75)))
# gravité
hk = sum(1 for r in rows if r["hosp"]); c = php["severity"]["overall"][0]["cell"]
if 0 < hk < 5: chk("hosp supprimée", c["sup"], True)
else: chk("hosp k", c["k"], hk); chk("hosp n", c["n"], len(rows))
# aucune donnée nominative / texte libre en sortie
blob = json.dumps(php, ensure_ascii=False)
for forb in ["PATIENT FICTIF", "ADRESSE FICTIVE", "vésiculeuse sur", "RAS"]: chk("fuite " + forb, forb in blob, False)
# suppression : aucune cellule masquée ne porte de k
def walk(o):
    if isinstance(o, dict):
        if o.get("sup") is True and ("k" in o) and o["k"] is not None: yield o
        for v in o.values(): yield from walk(v)
    elif isinstance(o, list):
        for v in o: yield from walk(v)
chk("cellules supprimées sans valeur", len(list(walk(php))), 0)
print("  OK" if bad == 0 else f"  {bad} écart(s)"); sys.exit(1 if bad else 0)
