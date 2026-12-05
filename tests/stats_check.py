#!/usr/bin/env python3
"""Associations : tableaux 2×2 recomptés indépendamment depuis le fixture (quelques expositions), puis p-values, OR, RR, IC95 %, BH et
Mantel-Haenszel recalculés avec scipy / formules réécrites et comparés à la sortie PHP. Usage : stats_check.py <issue> <ajust> <famille> [region]"""
import json, sys, re, subprocess, math, datetime as dt, unicodedata
from scipy.stats import fisher_exact, chi2_contingency, chi2, norm, false_discovery_control
outc, adj, fam = sys.argv[1:4]; region = sys.argv[4] if len(sys.argv) > 4 else ""
fx = json.load(open("tests/fixtures/mpox_synthetic.json")); H = fx["headers"]; ix = {h: i for i, h in enumerate(H)}
php = json.loads(subprocess.check_output(["php", "tests/stats_dump.php", outc, adj, fam, region, "0"], env={"APP_ENV": "local", "PATH": "/usr/bin:/usr/local/bin:/bin"}))
Z = norm.ppf(.975); bad = 0
def chk(n, a, b, tol=0):
    global bad
    ok = (a == b) if tol == 0 else (a is not None and b is not None and abs(a - b) <= tol * max(1e-12, abs(b)))
    if not ok: bad += 1; print(f"  ECART {n}: php={a} indépendant={b}")
def norm_t(s): return "".join(c for c in unicodedata.normalize("NFD", s.lower()) if unicodedata.category(c) != "Mn")
# ── 1) recomptage de quelques tableaux depuis le Sheet ─────────────────────
rows = []
for r in fx["rows"]:
    if not any(c.strip() for c in r): continue
    if region and r[ix["Region"]] != region: continue
    rows.append(r)
def status(r):
    for c in ("Classification", "Conclusion 1"):
        v = r[ix[c]].lower()
        if v.strip(): return "confirmed" if "positif" in v else "negative" if "gatif" in v else "probable" if "probable" in v else "other"
    return "unknown"
def event(r):
    if outc == "hosp": return r[ix["Hospitalisation"]].lower().startswith("oui")
    if outc == "death":
        ev = r[ix["Evolution"]].lower() if "Evolution" in ix else ""
        dead = r[ix["Décès oui/non"]].lower().startswith("oui") or "déc" in ev or "dec" in ev or r[ix["Date de décès"]].strip() != "" if "Date de décès" in ix else r[ix["Décès oui/non"]].lower().startswith("oui") or "déc" in ev
        return True if dead else (None if ev.strip() == "" else False)
    s = status(r); return True if s == "confirmed" else False if s == "negative" else None
def sex(r): v = r[ix["Sexe"]].lower(); return "M" if v == "m" or v.startswith(("masc", "h")) else "F" if v == "f" or v.startswith(("fem", "fém")) else "U"
def tab(exp):
    a = b = c = d = 0
    for r in rows:
        e = event(r); x = exp(r)
        if e is None or x is None: continue
        if x: a += e; b += (not e)
        else: c += e; d += (not e)
    return [a, b, c, d]
def txt(r): return norm_t(" ; ".join(r[ix[k]] for k in ["Symptomes( Déf de cas)", "Principales manifestations cliniques", "Autres manifestation( Autre que déf de cas)"]))
def has_info(r): t = txt(r).replace(";", "").strip(); return t not in ("", "na", "nd", "-", "non renseigne")
R = {t["label"]: t for t in php["rows"]}
if fam != "signs" and "Sexe féminin (vs masculin)" in R:
    chk("2x2 sexe", [R["Sexe féminin (vs masculin)"][k] for k in "abcd"], tab(lambda r: None if sex(r) == "U" else sex(r) == "F"))
if fam != "signs" and "VIH positif (vs négatif)" in R:
    v = lambda r: r[ix["Statut VIH( confirmé, Negatif, NON RENSEIGNE)"]].lower()
    chk("2x2 VIH", [R["VIH positif (vs négatif)"][k] for k in "abcd"], tab(lambda r: True if ("pos" in v(r) or "confirm" in v(r)) else False if ("neg" in v(r) or "nég" in v(r)) else None))
if fam != "factors":
    for lab, kw in [("Fièvre", "fievre"), ("Adénopathies", "adenopathie"), ("Asthénie", "asthenie")]:
        k = lab + " (mentionné vs non mentionné)"
        if k in R:
            neg = lambda r: "afebrile" in txt(r) if kw == "fievre" else False
            chk("2x2 " + lab, [R[k][x] for x in "abcd"], tab(lambda r: None if not has_info(r) else (kw in txt(r) and not neg(r))))
# ── 2) statistiques recalculées avec scipy à partir de (a,b,c,d) ───────────
ps = []
for t in php["rows"]:
    a, b, c, d = (t[k] for k in "abcd"); n = a + b + c + d; tbl = [[a, b], [c, d]]
    exp = [[(a+b)*(a+c)/n, (a+b)*(b+d)/n], [(c+d)*(a+c)/n, (c+d)*(b+d)/n]]
    p = chi2_contingency(tbl, correction=False)[1] if min(map(min, exp)) >= 5 else fisher_exact(tbl)[1]
    chk(t["label"] + " p", t["p"], p, 1e-6); chk(t["label"] + " test", t["test"], "Khi-deux de Pearson" if min(map(min, exp)) >= 5 else "Test exact de Fisher")
    A, B, C, D = (a+.5, b+.5, c+.5, d+.5) if 0 in (a, b, c, d) else (a, b, c, d)
    o = A*D/(B*C); se = math.sqrt(1/A+1/B+1/C+1/D)
    chk(t["label"] + " OR", t["or"], o, 1e-9); chk(t["label"] + " OR lo", t["or_lo"], math.exp(math.log(o)-Z*se), 1e-9); chk(t["label"] + " OR hi", t["or_hi"], math.exp(math.log(o)+Z*se), 1e-9)
    rr = (A/(A+B))/(C/(C+D)); se = math.sqrt(1/A-1/(A+B)+1/C-1/(C+D))
    chk(t["label"] + " RR", t["rr"], rr, 1e-9); chk(t["label"] + " RR lo", t["rr_lo"], math.exp(math.log(rr)-Z*se), 1e-9)
    chk(t["label"] + " corrigé", t["corrected"], 0 in (a, b, c, d)); ps.append(t["p"])
if ps:
    q = false_discovery_control(ps, method="bh")
    for t, qq in zip(php["rows"], q): chk(t["label"] + " q (BH)", t["q"], float(qq), 1e-9)
chk("nb significatifs", php["n_sig"], sum(p < .05 for p in ps)); chk("tri par p", [t["p"] for t in php["rows"]], sorted(t["p"] for t in php["rows"]))
# ── 3) Mantel-Haenszel : recomptage des strates puis formules RGB réécrites ─
def mh(strata):
    R = S = PR = PS = QS = sa = E = V = 0.0; used = 0
    for a, b, c, d in strata:
        n = a+b+c+d
        if n < 2 or 0 in (a+b, c+d, a+c, b+d): continue
        used += 1; r = a*d/n; s = b*c/n; P = (a+d)/n; Q = (b+c)/n
        R += r; S += s; PR += P*r; PS += P*s+Q*r; QS += Q*s; sa += a; E += (a+b)*(a+c)/n; V += (a+b)*(c+d)*(a+c)*(b+d)/(n*n*(n-1))
    if not used or R <= 0 or S <= 0 or V <= 0: return None
    o = R/S; se = math.sqrt(PR/(2*R*R)+PS/(2*R*S)+QS/(2*S*S)); return o, math.exp(math.log(o)-Z*se), math.exp(math.log(o)+Z*se), chi2.sf((sa-E)**2/V, 1), used
if adj != "none" and fam != "factors":
    for lab, kw in [("Fièvre", "fievre"), ("Adénopathies", "adenopathie")]:
        k = lab + " (mentionné vs non mentionné)"
        if k not in R: continue
        st = {}
        for r in rows:
            e = event(r)
            if e is None or not has_info(r): continue
            sv = (None if sex(r) == "U" else sex(r)) if adj == "sex" else None
            if adj == "age":
                try: age = round(float(r[ix["Age (année)"]].replace(",", ".")))
                except ValueError: age = None
                sv = None if age is None or age < 0 or age > 120 else "<1" if age < 1 else "1-4" if age < 5 else "5-14" if age < 15 else "15-49" if age < 50 else "50+"
            if sv is None: continue
            x = kw in txt(r) and not (kw == "fievre" and "afebrile" in txt(r)); st.setdefault(sv, [0, 0, 0, 0])[(0 if e else 1) if x else (2 if e else 3)] += 1
        m = mh(list(st.values())); a = R[k]["adj"]
        if m is None: chk(k + " MH non calculable", a, None)
        else:
            chk(k + " OR MH", a["or"], m[0], 1e-9); chk(k + " MH lo", a["lo"], m[1], 1e-9); chk(k + " MH hi", a["hi"], m[2], 1e-9); chk(k + " MH p", a["p"], m[3], 1e-7); chk(k + " MH strates", a["strata"], m[4])
print("  OK" if bad == 0 else f"  {bad} écart(s)"); sys.exit(1 if bad else 0)
