/* Page Prévisions & ML : courbe observé/prévu avec bandes, districts en hausse, calibration, importance, scénario. */
(function () {
  'use strict';
  if (typeof Chart === 'undefined') return;
  const fr = (v, d = 1) => v.toLocaleString('fr-FR', { maximumFractionDigits: d, minimumFractionDigits: d });
  const grid = { color: '#e5e7eb' };
  const F = window.ML_FC, el = id => document.getElementById(id);
  if (F && el('cFc')) {
    const labels = F.labels.concat(F.fc.map(r => r.week)), n = F.labels.length, pad = a => Array(n).fill(null).concat(a);
    const link = (a) => { const o = Array(n - 1).fill(null); o.push(F.obs[n - 1]); return o.concat(a); };
    new Chart(el('cFc'), { type: 'line', data: { labels, datasets: [
      { label: 'IC 95 % (bas)', data: link(F.fc.map(r => r.lo95)), borderWidth: 0, pointRadius: 0, backgroundColor: 'rgba(15,108,189,.10)', fill: false },
      { label: 'IC 95 %', data: link(F.fc.map(r => r.hi95)), borderWidth: 0, pointRadius: 0, backgroundColor: 'rgba(15,108,189,.10)', fill: '-1' },
      { label: 'IC 80 % (bas)', data: link(F.fc.map(r => r.lo80)), borderWidth: 0, pointRadius: 0, fill: false },
      { label: 'IC 80 %', data: link(F.fc.map(r => r.hi80)), borderWidth: 0, pointRadius: 0, backgroundColor: 'rgba(15,108,189,.22)', fill: '-1' },
      { label: 'Observé', data: F.obs.concat(F.fc.map(() => null)), borderColor: '#1e293b', backgroundColor: '#1e293b', borderWidth: 2, pointRadius: 2, tension: .2 },
      { label: 'Prévu', data: link(F.fc.map(r => r.point)), borderColor: '#e3742f', backgroundColor: '#e3742f', borderWidth: 2.5, borderDash: [6, 4], pointRadius: 3, tension: .2 },
    ] }, options: { responsive: true, maintainAspectRatio: false, interaction: { mode: 'index', intersect: false },
      plugins: { legend: { labels: { filter: i => !/\(bas\)/.test(i.text) } }, tooltip: { filter: i => !/\(bas\)/.test(i.dataset.label) } },
      scales: { x: { ticks: { maxTicksLimit: 14, maxRotation: 0 }, grid: { display: false } }, y: { beginAtZero: true, title: { display: true, text: 'Cas par semaine' }, grid } } } });
  }
  const H = window.ML_HOT || [];
  if (H.length && el('cHot')) new Chart(el('cHot'), { type: 'bar', data: { labels: H.map(r => r.d), datasets: [
    { label: '4 semaines précédentes', data: H.map(r => r.p), backgroundColor: '#94a3b8' }, { label: '4 dernières semaines', data: H.map(r => r.r), backgroundColor: '#dc2626' }] },
    options: { responsive: true, maintainAspectRatio: false, scales: { x: { ticks: { maxRotation: 60, autoSkip: false }, grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0 }, grid } } } });
  const C = window.ML_CLF; if (!C) return;
  if (el('cCal')) new Chart(el('cCal'), { type: 'line', data: { datasets: [
    { label: 'Calibration parfaite', data: [{ x: 0, y: 0 }, { x: 1, y: 1 }], borderColor: '#94a3b8', borderDash: [5, 5], pointRadius: 0, borderWidth: 1.5 },
    { label: 'Observé vs prédit', data: C.cal.map(c => ({ x: c.pred, y: c.obs })), borderColor: '#0f6cbd', backgroundColor: '#0f6cbd', pointRadius: 4, borderWidth: 2 }] },
    options: { responsive: true, maintainAspectRatio: false, parsing: false, scales: { x: { type: 'linear', min: 0, max: 1, title: { display: true, text: 'Risque prédit moyen' }, grid }, y: { type: 'linear', min: 0, max: 1, title: { display: true, text: 'Fréquence observée' }, grid } },
      plugins: { tooltip: { callbacks: { label: i => 'prédit ' + fr(i.parsed.x * 100) + ' % ; observé ' + fr(i.parsed.y * 100) + ' %' } } } } });
  if (el('cImp')) new Chart(el('cImp'), { type: 'bar', data: { labels: C.imp.map(i => i.label.length > 40 ? i.label.slice(0, 38) + '…' : i.label), datasets: [{ label: 'Baisse d\'AUC', data: C.imp.map(i => i.drop), backgroundColor: C.imp.map(i => i.drop > 0 ? '#7c3aed' : '#cbd5e1') }] },
    options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { title: { display: true, text: 'Baisse d\'AUC quand la variable est permutée' }, grid }, y: { grid: { display: false } } } } });
  const host = el('mlScen'); if (!host || !C.useful) return;
  const box = {}; const risk = el('mlRisk');
  const groups = [['age:', 'Tranche d\'âge'], ['hiv', 'VIH'], ['vac', 'Vaccination']];
  const upd = () => { let z = C.b0; C.coef.forEach(c => { if (box[c.name] && box[c.name].checked) z += c.beta; }); risk.textContent = fr(100 / (1 + Math.exp(-z)), 1) + ' %'; };
  C.coef.forEach(c => { const l = document.createElement('label'), i = document.createElement('input'); i.type = 'checkbox'; i.dataset.n = c.name; box[c.name] = i;
    i.addEventListener('change', () => { // modalités exclusives au sein d'un même facteur
      if (i.checked) { const g = groups.find(g => c.name.startsWith(g[0])); if (g) C.coef.forEach(o => { if (o.name !== c.name && o.name.startsWith(g[0])) box[o.name].checked = false; }); } upd(); });
    l.appendChild(i); l.appendChild(document.createTextNode(c.label)); host.appendChild(l); });
  upd();
})();
