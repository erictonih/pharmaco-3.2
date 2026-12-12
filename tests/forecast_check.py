"""Prévision : recalcul indépendant (numpy / scikit-learn) vs PHP. usage: forecast_check.py <seed|fixture> <horizon> <trim>"""
import sys, json, subprocess, numpy as np
from sklearn.linear_model import PoissonRegressor
src, H, trim = sys.argv[1], int(sys.argv[2]), int(sys.argv[3])
if src == 'fixture':
    out = subprocess.run(['php', '-r', '''require "src/bootstrap.php";use Pharmaco\\Sheets\\FixtureSheetsSource;use Pharmaco\\Services\\{MpoxDataset,EpiAnalyticsService};
$ds=MpoxDataset::load(new FixtureSheetsSource("tests/fixtures/mpox_synthetic.json"));$t=(new EpiAnalyticsService($ds))->timeSeries();echo json_encode(array_combine($t["weeks"]["labels"],$t["weeks"]["total"]));'''], capture_output=True, text=True).stdout
    series = json.loads(out)
else:
    rng = np.random.default_rng(int(src)); n = 40 + int(src) % 20
    mu = 20 * np.exp(0.05 * np.sin(np.arange(n) / 6) * 4 + (int(src) % 3 - 1) * 0.02 * np.arange(n))
    y = rng.negative_binomial(8, 8 / (8 + mu)); 
    from datetime import date, timedelta
    d0 = date(2025, 1, 6); series = {}
    for i, v in enumerate(y):
        iso = (d0 + timedelta(weeks=i)).isocalendar(); series[f"{iso[0]}-W{iso[1]:02d}"] = int(v)
r = json.loads(subprocess.run(['php', 'tests/forecast_dump.php', str(H), str(trim)], input=json.dumps(series), capture_output=True, text=True).stdout)
fails = []
def chk(name, ok, extra=''):
    if not ok: fails.append(name); print('  ECHEC', name, extra)
if not r['ok']:
    print('série courte :', r['warnings']); sys.exit(0)
y = np.array(r['observed']); n = len(y)
chk('longueur série', n == len(series) - trim)
# --- tendance de Poisson vs sklearn (MLE) ---
k = 6; yy = y[-k:]; t = np.arange(k).reshape(-1, 1)
m = PoissonRegressor(alpha=0, tol=1e-12, max_iter=10000).fit(t, yy)
p = r['dbg']['pois']
chk('poisson pente', abs(m.coef_[0] - p['b']) < 1e-5, (m.coef_[0], p['b'])); chk('poisson const', abs(m.intercept_ - p['a']) < 1e-4, (m.intercept_, p['a']))
mu = np.exp(m.intercept_ + m.coef_[0] * t.ravel()); X = np.c_[np.ones(k), t.ravel()]
cov = np.linalg.inv(X.T @ (X * mu[:, None])); phi = max(1.0, (((yy - mu) ** 2 / mu).sum()) / (k - 2))
chk('poisson se', abs(np.sqrt(phi * cov[1, 1]) - p['se_b']) < 1e-4, (np.sqrt(phi * cov[1, 1]), p['se_b']))
g = r['growth']; b = m.coef_[0]; se = np.sqrt(phi * cov[1, 1])
chk('croissance %', abs(g['pct'] - (np.exp(b) - 1) * 100) < 1e-3); chk('IC croissance', abs(g['lo'] - (np.exp(b - 1.96 * se) - 1) * 100) < 1e-2 and abs(g['hi'] - (np.exp(b + 1.96 * se) - 1) * 100) < 1e-2)
if b > 1e-9: chk('temps de doublement', abs(g['double'] - np.log(2) / b) < 1e-4)
# --- SES et Holt : recomputation indépendante de la grille ---
best = None
for a in [.1,.2,.3,.4,.5,.6,.7,.8,.9]:
    l = y[0]; sse = 0
    for v in y[1:]: e = v - l; sse += e * e; l += a * e
    if best is None or sse < best[0]: best = (sse, a, l)
s = r['dbg']['ses']; chk('SES alpha', abs(s['alpha'] - best[1]) < 1e-12); chk('SES niveau', abs(s['level'] - best[2]) < 1e-8); chk('SES sce', abs(s['sse'] - best[0]) < 1e-6)
best = None
for a in [.2,.4,.6,.8]:
    for bb in [.05,.1,.2,.4]:
        for ph in [.8,.9,.98]:
            # forme standard (niveau/tendance) : bêta* = bêta / alpha
            l, tr = y[0], y[1] - y[0]; sse = 0; bs = bb / a
            for v in y[1:]:
                f = l + ph * tr; sse += (v - f) ** 2; ln = a * v + (1 - a) * f; tr = bs * (ln - l) + (1 - bs) * ph * tr; l = ln
            if best is None or sse < best[0] - 1e-12: best = (sse, a, bb, ph, l, tr)
h = r['dbg']['holt']
chk('Holt paramètres', (h['alpha'], h['beta'], h['phi']) == best[1:4], (h, best)); chk('Holt niveau/tendance', abs(h['level'] - best[4]) < 1e-6 and abs(h['trend'] - best[5]) < 1e-6)
# --- backtest : naïf et MM4 recalculés sur toutes les origines ---
last = n - 4; first = max(10, last - 12 + 1)
def bt(fn):
    P = [(fn(y[:o], k), y[o + k - 1]) for o in range(first, last + 1) for k in range(1, 5)]
    e = np.array([f - o for f, o in P]); f = np.array([a for a, _ in P]); o_ = np.array([b for _, b in P]); d = np.abs(f) + np.abs(o_)
    return np.abs(e).mean(), np.sqrt((e ** 2).mean()), (np.where(d > 0, 2 * np.abs(e) / np.where(d > 0, d, 1), 0)).mean() * 100
for key, fn in [('naive', lambda tr, k: tr[-1]), ('ma4', lambda tr, k: tr[-4:].mean())]:
    mae, rmse, sm = bt(fn); M = r['models'][key]
    chk(key + ' MAE', abs(M['mae'] - mae) < 1e-8); chk(key + ' RMSE', abs(M['rmse'] - rmse) < 1e-8); chk(key + ' sMAPE', abs(M['smape'] - sm) < 1e-6)
# --- métriques du meilleur modèle à partir des paires fournies + quantiles des intervalles ---
P = np.array(r['backtest_pairs']); e = P[:, 2] - P[:, 3]; M = r['models'][r['best']]
chk('meilleur MAE', abs(np.abs(e).mean() - M['mae']) < 1e-8); chk('meilleur RMSE', abs(np.sqrt((e ** 2).mean()) - M['rmse']) < 1e-8)
chk('meilleur = MAE minimale', all(M['mae'] <= v['mae'] + 1e-9 for v in r['models'].values()))
for row in r['forecast']:
    kk = min(row['h'], 4); ae = np.abs(P[P[:, 1] == kk][:, 2] - P[P[:, 1] == kk][:, 3])
    sc = np.sqrt(row['h'] / 4) if row['h'] > 4 else 1
    chk(f"IC80 h{row['h']}", abs(row['hi80'] - row['point'] - np.quantile(ae, .8) * sc) < 1e-6); chk(f"IC95 h{row['h']}", abs(row['hi95'] - row['point'] - np.quantile(ae, .95) * sc) < 1e-6)
    chk(f"bas >= 0 h{row['h']}", row['lo80'] >= 0 and row['lo95'] >= 0 and row['lo95'] <= row['lo80'] <= row['point'] <= row['hi80'] <= row['hi95'])
chk('semaines futures consécutives', r['forecast'][0]['week'] > r['labels'][-1])
print('  ', 'OK' if not fails else 'ÉCHECS ' + str(fails), '| meilleur', r['best'], '| n', n)
sys.exit(1 if fails else 0)
