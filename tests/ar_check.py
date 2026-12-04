#!/usr/bin/env python3
"""Taux d'attaque : recalcul indépendant (Python pur) comparé à la sortie PHP. Usage : ar_check.py <basis> [region]"""
import json, sys, re, subprocess, math, datetime as dt, unicodedata
basis = sys.argv[1]; region = sys.argv[2] if len(sys.argv) > 2 else ""
fx = json.load(open("tests/fixtures/mpox_synthetic.json")); H = fx["headers"]; ix = {h: i for i, h in enumerate(H)}
php = json.loads(subprocess.check_output(["php", "tests/ar_dump.php", basis, region], env={"APP_ENV": "local", "PATH": "/usr/bin:/usr/local/bin:/bin"}))
POP = json.load(open("config/district_population.json"))["populations"]
def key(s):
    s = "".join(c for c in unicodedata.normalize("NFD", s.lower()) if unicodedata.category(c) != "Mn")
    k = re.sub(r"[^a-z0-9]+", "", s); k = re.sub(r"(?<=[a-z])1$", "i", k); k = re.sub(r"(?<=[a-z])2$", "ii", k)
    return {"toliaryi": "toliarai", "antanimorasud": "antanimoraatsimo", "amboasarysud": "amboasaryatsimo"}.get(k, k)
PK = {key(n): (n, p) for n, p in POP.items()}
def pdate(s):
    s = s.strip(); m = re.match(r"^(\d{1,2})/(\d{1,2})/(\d{4})", s)
    if m: return dt.date(int(m[3]), int(m[2]), int(m[1]))
    m = re.match(r"^(\d{4})-(\d{2})-(\d{2})", s)
    if m: return dt.date(int(m[1]), int(m[2]), int(m[3]))
    return dt.date(1899, 12, 30) + dt.timedelta(days=int(s)) if s.isdigit() else None
def status(r):
    for c in ("Classification", "Conclusion 1"):
        v = r[ix[c]].lower()
        if v.strip():
            if "positif" in v: return "confirmed"
            if "probable" in v: return "probable"
            return "other"
    return "unknown"
# région d'un district = la plus fréquente dans le Sheet complet
from collections import Counter, defaultdict
rc = defaultdict(Counter)
for r in fx["rows"]:
    k = key(r[ix["District"]])
    if k in PK and r[ix["Region"]].strip(): rc[k][r[ix["Region"]]] += 1
reg = {}
for k, c in rc.items(): m = max(c.values()); reg[k] = sorted(x for x, v in c.items() if v == m)[0]
# NB : en cas d'égalité PHP prend le premier selon arsort (stable) ; le fixture n'en contient pas (vérifié ci-dessous)
for k, c in rc.items(): assert list(c.values()).count(max(c.values())) == 1, "égalité de régions"
scope = {k: v for k, v in PK.items() if not region or reg.get(k) == region}
pop_total = sum(p for _, p in scope.values())
cnt = Counter(); unm = 0; wk = defaultdict(Counter); nowk = 0
for r in fx["rows"]:
    if region and r[ix["Region"]] != region: continue
    if not any(c.strip() for c in r): continue
    st = status(r)
    if not (basis == "all" or st == "confirmed" or (basis == "cp" and st == "probable")): continue
    k = key(r[ix["District"]])
    if k not in scope: unm += 1; continue
    cnt[k] += 1
    d = pdate(r[ix["Date de notification"]]) if r[ix["Date de notification"]].strip() else None
    if d is None: nowk += 1; continue
    y, w, _ = d.isocalendar(); wk[f"{y}-W{w:02d}"][k] += 1
bad = 0
def chk(n, a, b):
    global bad
    if a != b: bad += 1; print(f"  ECART {n}: php={a} indépendant={b}")
chk("pop périmètre", php["national"]["pop"], pop_total)
chk("cas pris en compte", php["national"]["cases"], sum(cnt.values()))
chk("cas non rattachés", php["unmatched_cases"], unm); chk("cas sans semaine", php["cases_without_week"], nowk)
chk("taux national", php["national"]["rate"], round(sum(cnt.values()) / pop_total * 1e5, 2))
chk("nb districts touchés", php["districts_with_cases"], len(cnt)); chk("districts du périmètre", php["districts_in_scope"], len(scope))
for d in php["districts"]:
    k = key(d["name"]); chk(d["name"] + " cas", d["cases"], cnt[k]); chk(d["name"] + " pop", d["pop"], PK[k][1])
    chk(d["name"] + " taux", d["rate"], round(cnt[k] / PK[k][1] * 1e5, 2)); chk(d["name"] + " région", d["region"], reg.get(k, ""))
    # IC95 % de Byar recalculé, et comparaison à l'IC exact de Poisson (tolérance 3 %)
    n = d["cases"]; lo = n * (1 - 1 / (9 * n) - 1.96 / (3 * math.sqrt(n))) ** 3; hi = (n + 1) * (1 - 1 / (9 * (n + 1)) + 1.96 / (3 * math.sqrt(n + 1))) ** 3
    chk(d["name"] + " IC", [d["lo"], d["hi"]], [round(max(0, lo) / d["pop"] * 1e5, 2), round(hi / d["pop"] * 1e5, 2)])
    try:
        if n < 5: raise ImportError  # l'approximation de Byar est moins précise pour n < 5 (écart connu, non testé contre l'exact)
        from scipy.stats import chi2
        elo = chi2.ppf(.025, 2 * n) / 2; ehi = chi2.ppf(.975, 2 * n + 2) / 2
        if abs(lo - elo) / elo > .03 or abs(hi - ehi) / ehi > .03: chk(d["name"] + " Byar vs exact", (round(lo, 2), round(hi, 2)), (round(elo, 2), round(ehi, 2)))
    except ImportError: pass
order = [d["rate"] for d in php["districts"]]; chk("tri décroissant", order, sorted(order, reverse=True))
# courbes : dernier point cumulé = cas avec semaine / population
labs = php["weeks"]["labels"]
if labs:
    tot_wk = sum(sum(c.values()) for c in wk.values()); chk("cumul final", php["weeks"]["cumulative_rate"][-1], round(tot_wk / pop_total * 1e5, 3))
    chk("incidence hebdo", php["weeks"]["weekly_rate"], [round(sum(wk[w].values()) / pop_total * 1e5, 3) for w in labs])
    chk("semaines sans trou", len(labs), (dt.date.fromisocalendar(int(labs[-1][:4]), int(labs[-1][-2:]), 1) - dt.date.fromisocalendar(int(labs[0][:4]), int(labs[0][-2:]), 1)).days // 7 + 1)
    for c in php["curves"]:
        k = key(c["name"]); run = 0; ser = []
        for w in labs: run += wk[w][k]; ser.append(round(run / PK[k][1] * 1e5, 3))
        chk("courbe " + c["name"], c["values"], ser)
print("  OK" if bad == 0 else f"  {bad} écart(s)"); sys.exit(1 if bad else 0)
