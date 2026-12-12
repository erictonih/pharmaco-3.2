"""Régression linéaire + fonctions spéciales : recalcul indépendant (numpy / scipy). usage: lm_check.py"""
import sys, json, subprocess, numpy as np
from scipy import stats, special
def php(d): return json.loads(subprocess.run(['php', 'tests/lm_dump.php'], input=json.dumps(d), capture_output=True, text=True).stdout)
fails = []
def chk(n, ok, e=''):
    if not ok: fails.append(n); print('  ECHEC', n, e)
# --- fonctions spéciales ---
rng = np.random.default_rng(0)
lg = [0.3, 1, 2.5, 7.7, 30, 150.5, 0.01]; ib = [[x, a, b] for x, a, b in zip(rng.uniform(.01, .99, 30), rng.uniform(.3, 40, 30), rng.uniform(.3, 40, 30))]
tp = [[t, df] for t, df in [(0.5, 3), (2.1, 10), (-3.4, 25), (8.0, 4), (1.96, 1000), (0.0, 7), (12, 100)]]; tq = [[.975, df] for df in [2, 5, 10, 30, 100, 1000]] + [[.9, 7], [.995, 15]]
fs = [[f, d1, d2] for f, d1, d2 in [(1.5, 2, 10), (4.2, 5, 30), (10, 1, 100), (0.3, 8, 8), (25, 3, 12)]]; nq = [1e-6, 0.001, 0.0124, 0.05, 0.3, 0.5, 0.8, 0.975, 0.999, 1 - 1e-7]
m = php({'mode': 'math', 'lg': lg, 'ib': ib, 'tp': tp, 'tq': tq, 'fs': fs, 'nq': nq})
chk('lgamma', np.allclose(m['lg'], special.gammaln(lg), atol=1e-9, rtol=1e-10)); chk('incbeta', np.allclose(m['ib'], [special.betainc(a, b, x) for x, a, b in ib], atol=1e-10))
chk('t bilatéral', np.allclose(m['tp'], [2 * stats.t.sf(abs(t), d) for t, d in tp], rtol=1e-8, atol=1e-12), m['tp']); chk('quantile t', np.allclose(m['tq'], [stats.t.ppf(p, d) for p, d in tq], rtol=1e-7))
chk('F', np.allclose(m['fs'], [stats.f.sf(f, a, b) for f, a, b in fs], rtol=1e-7, atol=1e-12)); chk('quantile normal', np.allclose(m['nq'], stats.norm.ppf(nq), rtol=1e-7, atol=1e-8), (m['nq'], stats.norm.ppf(nq)))
# --- OLS multiple ---
def ols_case(seed, n, p, noise):
    r = np.random.default_rng(seed); X = r.normal(size=(n, p)); X[:, 0] = (X[:, 0] > 0).astype(float); 
    if p > 2: X[:, 1] = X[:, 1] + 0.5 * X[:, 2]
    b = r.normal(size=p + 1); y = b[0] + X @ b[1:] + r.normal(scale=noise, size=n)
    o = php({'mode': 'ols', 'X': X.tolist(), 'y': y.tolist()}); Z = np.c_[np.ones(n), X]
    beta, *_ = np.linalg.lstsq(Z, y, rcond=None); res = y - Z @ beta; df = n - p - 1; s2 = res @ res / df; V = np.linalg.inv(Z.T @ Z); se = np.sqrt(s2 * np.diag(V)); t = beta / se; pv = 2 * stats.t.sf(abs(t), df)
    tq_ = stats.t.ppf(.975, df); tag = f'[n={n},p={p}] '
    c = o['coef']; chk(tag + 'beta', np.allclose([x['beta'] for x in c], beta, atol=1e-8)); chk(tag + 'se', np.allclose([x['se'] for x in c], se, rtol=1e-8)); chk(tag + 't', np.allclose([x['t'] for x in c], t, rtol=1e-7))
    chk(tag + 'p', np.allclose([x['p'] for x in c], pv, rtol=1e-6, atol=1e-14)); chk(tag + 'IC', np.allclose([x['lo'] for x in c], beta - tq_ * se, atol=1e-7) and np.allclose([x['hi'] for x in c], beta + tq_ * se, atol=1e-7))
    sst = ((y - y.mean()) ** 2).sum(); r2 = 1 - (res @ res) / sst; chk(tag + 'R2', abs(o['r2'] - r2) < 1e-10); chk(tag + 'R2aj', abs(o['r2_adj'] - (1 - (1 - r2) * (n - 1) / df)) < 1e-10)
    F = ((sst - res @ res) / p) / s2; chk(tag + 'F', abs(o['F'] - F) < 1e-6 * F); chk(tag + 'p(F)', abs(o['F_p'] - stats.f.sf(F, p, df)) < 1e-9 + 1e-6 * stats.f.sf(F, p, df)); chk(tag + 'RMSE', abs(o['rmse'] - np.sqrt(s2)) < 1e-10)
    chk(tag + 'DW', abs(o['dw'] - (np.diff(res) ** 2).sum() / (res @ res)) < 1e-9); h = np.einsum('ij,jk,ik->i', Z, V, Z); st = np.sort(res / np.sqrt(s2 * (1 - h)))
    chk(tag + 'résidus studentisés (Q-Q)', np.allclose([q['r'] for q in o['qq']], st, atol=1e-8)); chk(tag + 'quantiles théoriques', np.allclose([q['q'] for q in o['qq']], stats.norm.ppf((np.arange(1, n + 1) - .375) / (n + .25)), atol=1e-7))
    if p > 1: R = np.corrcoef(X.T); chk(tag + 'VIF', np.allclose(o['vif'], np.diag(np.linalg.inv(R)), rtol=1e-7))
for a in [(1, 40, 3, 1.0), (2, 200, 6, 2.0), (3, 25, 1, .5), (4, 1000, 8, 3.0)]: ols_case(*a)
chk('singulier -> null', php({'mode': 'ols', 'X': [[1, 2], [2, 4], [3, 6], [4, 8], [5, 10], [6, 12]], 'y': [1, 2, 3, 4, 5, 7]}) is None)
# --- tendance : bande de confiance / prédiction ---
y = (20 + 1.5 * np.arange(30) + np.random.default_rng(9).normal(scale=4, size=30)).round().tolist(); lab = [f'2026-W{i+1:02d}' for i in range(30)]
for N, H in [(0, 4), (12, 6)]:
    o = php({'mode': 'trend', 'labels': lab, 'y': y, 'n': N, 'h': H}); yy = np.array(y[-(N or 30):]); m_ = len(yy); t = np.arange(m_); sl, ic, *_ = stats.linregress(t, yy)
    chk(f'tendance pente N={N}', abs(o['slope'] - sl) < 1e-8); res = yy - (ic + sl * t); s = np.sqrt(res @ res / (m_ - 2)); tq_ = stats.t.ppf(.975, m_ - 2); sxx = ((t - t.mean()) ** 2).sum()
    for L in o['line']:
        mu = ic + sl * L['t']; sm = s * np.sqrt(1 / m_ + (L['t'] - t.mean()) ** 2 / sxx); sp = np.sqrt(s * s + sm * sm)
        chk('bande', abs(L['fit'] - mu) < 1e-8 and abs(L['ci_lo'] - (mu - tq_ * sm)) < 1e-8 and abs(L['pi_hi'] - (mu + tq_ * sp)) < 1e-8, L)
    chk('prolongement', sum(1 for L in o['line'] if L['future']) == H and o['line'][-1]['label'] > o['line'][m_ - 1]['label'])
print('  ', 'OK' if not fails else 'ÉCHECS ' + str(fails)); sys.exit(1 if fails else 0)
