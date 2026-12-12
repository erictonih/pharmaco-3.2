"""Districts en hausse : recalcul indépendant (scipy binomtest, false_discovery_control). usage: hot_check.py <trim>"""
import sys, json, subprocess, collections
from datetime import date
from scipy.stats import binomtest, false_discovery_control
trim = int(sys.argv[1]); r = json.loads(subprocess.run(['php', 'tests/hot_dump.php', str(trim)], capture_output=True, text=True).stdout)
fails = []
def chk(n, ok, e=''):
    if not ok: fails.append(n); print('  ECHEC', n, e)
def idx(w): y, n = w.split('-W'); return date.fromisocalendar(int(y), int(n), 1).toordinal() // 7
wk = [idx(c['w']) for c in r['cases'] if c['w']]; end = max(wk) - trim; rs = end - 3; ps = rs - 4
cnt = collections.defaultdict(lambda: [0, 0])
for c in r['cases']:
    if not c['w'] or c['d'] in ('', 'Non renseigné'): continue
    i = idx(c['w'])
    if rs <= i <= end: cnt[c['d']][0] += 1
    elif ps <= i < rs: cnt[c['d']][1] += 1
cnt = {d: v for d, v in cnt.items() if sum(v) > 0}
chk('districts', set(cnt) == {x['district'] for x in r['rows']}, (len(cnt), len(r['rows'])))
tested = [d for d, v in cnt.items() if sum(v) >= 5]; p = [binomtest(cnt[d][0], sum(cnt[d]), 0.5).pvalue for d in tested]; q = dict(zip(tested, false_discovery_control(p, method='bh'))); pp = dict(zip(tested, p))
for x in r['rows']:
    d = x['district']; chk('effectifs ' + d, [x['recent'], x['prior']] == cnt[d])
    if d in pp: chk('p ' + d, abs(x['p'] - pp[d]) < 1e-9, (x['p'], pp[d])); chk('q ' + d, abs(x['q'] - q[d]) < 1e-9, (x['q'], q[d]))
    else: chk('non testé ' + d, x['p'] is None and x['status'] == 'peu de cas')
    exp = 'peu de cas' if d not in pp else ('en hausse' if q[d] < .05 and cnt[d][0] > cnt[d][1] and cnt[d][0] >= 3 else ('en baisse' if q[d] < .05 and cnt[d][0] < cnt[d][1] else 'stable / indéterminé'))
    chk('statut ' + d, x['status'] == exp, (x['status'], exp))
chk('testés', r['tested'] == len(tested))
print('  ', 'OK' if not fails else 'ÉCHECS ' + str(fails), '| districts', len(cnt), '| testés', len(tested), '| hausse', r['n_up'], '| baisse', r['n_down'])
sys.exit(1 if fails else 0)
