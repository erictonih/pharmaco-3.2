"""Classification : recalcul indépendant (scikit-learn / numpy / scipy) vs PHP. usage: clf_check.py <issue> <fixture|synth:graine:n>"""
import sys, json, subprocess, numpy as np
from sklearn.linear_model import LogisticRegression
from sklearn.metrics import roc_auc_score, brier_score_loss
r = json.loads(subprocess.run(['php', 'tests/clf_dump.php', sys.argv[1], sys.argv[2]], capture_output=True, text=True).stdout)
if not r['ok']: print('  non ajusté :', r['warnings']); sys.exit(0)
fails = []
def chk(n, ok, e=''):
    if not ok: fails.append(n); print('  ECHEC', n, e)
D = r['dbg']; X = np.array(D['X']); y = np.array(D['y']); f0 = np.array(D['folds0']); n, p = X.shape
def zs(Xtr):
    mu = Xtr.mean(0); sd = Xtr.std(0); sd[sd < 1e-9] = 1; return mu, sd
# 1) modèle final : coefficients standardisés vs sklearn (C = 1/λ, intercept non pénalisé)
mu, sd = zs(X); m = LogisticRegression(C=1.0, tol=1e-10, max_iter=10000).fit((X - mu) / sd, y)
zc = D['z']; chk('intercept', abs(m.intercept_[0] - zc['b0']) < 1e-5, (m.intercept_[0], zc['b0'])); chk('coefficients', np.max(np.abs(m.coef_[0] - np.array(zc['w']))) < 1e-5, np.max(np.abs(m.coef_[0] - np.array(zc['w']))))
# 2) OR dans l'échelle d'origine
for c, w, s in zip(r['coef'], m.coef_[0], sd): chk('OR ' + c['name'], abs(c['or'] - np.exp(w / s)) < 1e-4 * max(1, c['or']), (c['or'], np.exp(w / s)))
# 3) prédictions hors échantillon de la répétition 0 : refit par pli avec sklearn
oof = np.zeros(n)
for k in range(5):
    tr, te = f0 != k, f0 == k; mu_, sd_ = zs(X[tr]); mk = LogisticRegression(C=1.0, tol=1e-10, max_iter=10000).fit((X[tr] - mu_) / sd_, y[tr]); oof[te] = mk.predict_proba((X[te] - mu_) / sd_)[:, 1]
chk('OOF répétition 0', np.max(np.abs(oof - np.array(D['oof0']))) < 1e-5, np.max(np.abs(oof - np.array(D['oof0']))))
# plis stratifiés
for k in range(5):
    chk(f'pli {k} stratifié', abs(y[f0 == k].sum() - y.sum() / 5) <= 1.0 + 1e-9, (y[f0 == k].sum(), y.sum() / 5))
# 4) AUC, IC Hanley-McNeil, Brier, calibration, Youden à partir des prédictions moyennes
pm = np.array(D['oof_mean']); a = roc_auc_score(y, pm); chk('AUC', abs(a - r['auc']) < 1e-9, (a, r['auc']))
np_, nn = y.sum(), (1 - y).sum(); q1 = a / (2 - a); q2 = 2 * a * a / (1 + a); se = np.sqrt((a * (1 - a) + (np_ - 1) * (q1 - a * a) + (nn - 1) * (q2 - a * a)) / (np_ * nn))
chk('IC AUC', abs(r['auc_ci']['lo'] - (a - 1.96 * se)) < 1e-9 and abs(r['auc_ci']['hi'] - min(1, a + 1.96 * se)) < 1e-9)
chk('Brier', abs(brier_score_loss(y, pm) - r['brier']) < 1e-10); chk('Brier réf', abs(np.mean((y.mean() - y) ** 2) - r['brier_ref']) < 1e-10)
chk('prévalence', abs(y.mean() - r['prevalence']) < 1e-12)
o = np.argsort(pm, kind='stable'); tot = 0
for q, c in enumerate(r['calibration']):
    s, e = int(np.floor(q * n / 10)), int(np.floor((q + 1) * n / 10)); ids = o[s:e]; tot += c['n']
    chk(f'calibration décile {q}', c['n'] == len(ids) and abs(c['pred'] - pm[ids].mean()) < 1e-6 and abs(c['obs'] - y[ids].mean()) < 1e-9 or abs(c['pred'] - pm[ids].mean()) < 1e-6 and abs(c['obs'] - y[ids].mean()) < 1e-9)
chk('calibration couvre tout', tot == n)
best = (-2, None)
for t in np.unique(np.round(pm, 6)):
    pos = pm >= t; sens = (pos & (y == 1)).sum() / np_; spec = (~pos & (y == 0)).sum() / nn
    if sens + spec - 1 > best[0] + 1e-12: best = (sens + spec - 1, (t, sens, spec))
T = r['threshold']; chk('Youden', abs(T['t'] - best[1][0]) < 1e-9 and abs(T['sens'] - best[1][1]) < 1e-9 and abs(T['spec'] - best[1][2]) < 1e-9, (T, best))
# 5) OOF : aucune fuite = ne dépend pas de l'issue du dossier testé : refit sans la ligne i ne change rien d'un pli à l'autre → déjà couvert par (3).
# 6) importance : triée, et AUC(OOF0) cohérente avec la baisse maximale possible
imp = [i['drop'] for i in r['importance']]; chk('importance triée', imp == sorted(imp, reverse=True)); chk('importance bornée', all(abs(v) <= 1 for v in imp))
chk('AUC âge seul entre 0 et 1', 0 <= r['auc_age'] <= 1)
if 'synth' in sys.argv[2]:
    chk('AUC > âge seul (VIH/fièvre informatifs)', r['auc'] > r['auc_age']); chk('AUC > 0.6', r['auc'] > 0.6)
    imps = {i['name']: i['drop'] for i in r['importance']}; chk('VIH positif important', imps['hivPos'] > 0.003, imps['hivPos'])
    cf = {c['name']: c for c in r['coef']}; chk('OR VIH ~ e^1.2 (vrai 3,3)', 2.0 < cf['hivPos']['or'] < 5.5, cf['hivPos']['or']); chk('OR vacciné < 1', cf['vacYes']['or'] < 1)
    chk('IC OR VIH contient la vérité', cf['hivPos']['lo'] < 3.32 < cf['hivPos']['hi'], (cf['hivPos']['lo'], cf['hivPos']['hi']))
    chk('calibration monotone approx', r['calibration'][-1]['obs'] > r['calibration'][0]['obs'])
print('  ', 'OK' if not fails else 'ÉCHECS ' + str(fails), '| AUC %.3f [%.3f ; %.3f]' % (r['auc'], r['auc_ci']['lo'], r['auc_ci']['hi']), '| n', n, '| ev', int(np_), '| %.2fs' % r['sec'])
sys.exit(1 if fails else 0)
