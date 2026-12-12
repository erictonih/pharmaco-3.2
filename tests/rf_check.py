"""Forêt aléatoire : vérifications indépendantes (scikit-learn, numpy). usage: rf_check.py <issue> <synth:graine:n>"""
import sys, json, subprocess, numpy as np
from sklearn.ensemble import RandomForestClassifier
from sklearn.tree import DecisionTreeClassifier
from sklearn.metrics import roc_auc_score, brier_score_loss
def php(*a): return json.loads(subprocess.run(['php', 'tests/rf_dump.php', *map(str, a)], capture_output=True, text=True).stdout)
out, src = sys.argv[1], sys.argv[2]; fails = []
def chk(n, ok, e=''):
    if not ok: fails.append(n); print('  ECHEC', n, e)
r = php(out, src, 100); D = r['dbg']; X = np.array(D['X']); y = np.array(D['y']); n, p = X.shape
use = np.array(D['oob_rows']); pr = np.array(D['oob_pred']); yy = y[use]
# 1) métriques OOB recalculées
chk('AUC OOB', abs(roc_auc_score(yy, pr) - r['auc']) < 1e-9); chk('Brier OOB', abs(brier_score_loss(yy, pr) - r['brier']) < 1e-10); chk('Brier réf', abs(np.mean((yy.mean() - yy) ** 2) - r['brier_ref']) < 1e-10)
a = r['auc']; np_ = yy.sum(); nn = len(yy) - np_; q1 = a / (2 - a); q2 = 2 * a * a / (1 + a); se = np.sqrt((a * (1 - a) + (np_ - 1) * (q1 - a * a) + (nn - 1) * (q2 - a * a)) / (np_ * nn)); chk('IC AUC', abs(r['auc_ci']['lo'] - (a - 1.96 * se)) < 1e-9)
o = np.argsort(pr, kind='stable'); m = len(pr)
for q, c in enumerate(r['calibration']):
    s, e = int(np.floor(q * m / 10)), int(np.floor((q + 1) * m / 10)); ids = o[s:e]; chk(f'calibration {q}', c['n'] == len(ids) and abs(c['pred'] - pr[ids].mean()) < 1e-9 and abs(c['obs'] - yy[ids].mean()) < 1e-9)
# 2) courbe ROC : départ (0,0), arrivée (1,1), monotone, aire ≈ AUC
R = np.array(r['roc']); chk('ROC bornes', tuple(R[0]) == (0, 0) and tuple(R[-1]) == (1, 1)); chk('ROC monotone', (np.diff(R[:, 0]) >= -1e-12).all() and (np.diff(R[:, 1]) >= -1e-12).all())
chk('ROC aire ≈ AUC', abs(np.trapezoid(R[:, 1], R[:, 0]) - r['auc']) < 0.01, (np.trapezoid(R[:, 1], R[:, 0]), r['auc']))
# 3) comparable à scikit-learn (mêmes hyperparamètres) : AUC OOB à ±0.03
sk = RandomForestClassifier(n_estimators=300, max_depth=6, min_samples_leaf=5, max_features=int(np.floor(np.sqrt(p))), oob_score=False, bootstrap=True, random_state=0, n_jobs=1)
sk = RandomForestClassifier(n_estimators=300, max_depth=6, min_samples_leaf=5, max_features=int(np.floor(np.sqrt(p))), oob_score=True, random_state=0).fit(X, y)
sa = roc_auc_score(y, sk.oob_decision_function_[:, 1]); chk('AUC OOB ≈ scikit-learn', abs(sa - r['auc']) < 0.03, (sa, r['auc']))
# 4) arbre unique déterministe (sans bootstrap, toutes variables) vs DecisionTreeClassifier
t = php(out, src, 1, 0, p, 6, 5); X1 = np.array(t['dbg']['X']); y1 = np.array(t['dbg']['y']); mine = np.array(t['dbg']['tree0_pred'])
dt = DecisionTreeClassifier(criterion='gini', max_depth=6, min_samples_leaf=5, min_impurity_decrease=1e-12, random_state=0).fit(X1, y1); ref = dt.predict_proba(X1)[:, 1]
agree = np.mean(np.abs(mine - ref) < 1e-9); chk('arbre unique = DecisionTree (prédictions)', agree > 0.97, agree)
chk('arbre unique : même AUC d\'apprentissage', abs(roc_auc_score(y1, mine) - roc_auc_score(y1, ref)) < 0.01, (roc_auc_score(y1, mine), roc_auc_score(y1, ref)))
# 5) importance, MDI, dépendance partielle, arbre
imp = r['importance']; chk('MDI normalisée', abs(sum(i['mdi'] for i in imp) - 1) < 1e-9); chk('importance triée', [i['perm'] for i in imp] == sorted([i['perm'] for i in imp], reverse=True))
if 'synth' in src:
    top = [i['name'] for i in imp[:4]]; chk('importance retrouve les vrais facteurs', 'hivPos' in top and 'sign:fievre' in top, top)
    pdd = {x['label']: x for x in r['pd']}; vih = [v for k, v in pdd.items() if k.startswith('VIH positif')]
    chk('PD VIH : présent > absent', bool(vih) and vih[0]['present'] > vih[0]['absent'], vih); chk('AUC > 0.6 (signal réel)', r['auc'] > 0.6)
chk('PD dans [0,1]', all(0 <= x['absent'] <= 1 and 0 <= x['present'] <= 1 for x in r['pd']))
tr = r['tree']; chk('racine = prévalence', abs(tr['rate'] - y.mean()) < 1e-9 and tr['n'] == n)
def ok(nd): return 'yes' not in nd or (nd['yes']['n'] + nd['no']['n'] == nd['n'] and ok(nd['yes']) and ok(nd['no']))
chk('effectifs de l\'arbre cohérents', ok(tr)); chk('forêt déterministe (même graine)', abs(php(out, src, 100)['auc'] - r['auc']) < 1e-12)
print('  ', 'OK' if not fails else 'ÉCHECS ' + str(fails), '| AUC OOB %.3f (sklearn %.3f) | %.1fs' % (r['auc'], sa, r['sec'])); sys.exit(1 if fails else 0)
