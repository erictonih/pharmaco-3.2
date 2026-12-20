/* Page Prévisions & ML : courbe observé/prévu avec bandes, districts en hausse, calibration, importance, scénario. */
(function () {
  'use strict';
  if (typeof Chart === 'undefined') return;
  const fr = (v, d = 1) => v.toLocaleString('fr-FR', { maximumFractionDigits: d, minimumFractionDigits: d });
  const grid = { color: '#e5e7eb' };
  const el = id => document.getElementById(id);
  const esc = t => String(t).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const pt = a => a.map(v => ({ x: v[0], y: v[1] }));
  const scatter = (id, data, xl, yl, extra) => el(id) && new Chart(el(id), { type: 'scatter', data: { datasets: [{ label: 'Observations', data: pt(data), backgroundColor: 'rgba(15,108,189,.55)', pointRadius: 3 }].concat(extra || []) },
    options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: !!extra } }, scales: { x: { title: { display: true, text: xl }, grid }, y: { title: { display: true, text: yl }, grid } } } });
  const diag = (lo, hi) => ({ type: 'line', label: 'y = x', data: [{ x: lo, y: lo }, { x: hi, y: hi }], borderColor: '#94a3b8', borderDash: [5, 5], pointRadius: 0, borderWidth: 1.5 });
  const flat = (lo, hi) => ({ type: 'line', label: 'Zéro', data: [{ x: lo, y: 0 }, { x: hi, y: 0 }], borderColor: '#dc2626', pointRadius: 0, borderWidth: 1.5 });
  const rng = a => [Math.min(...a), Math.max(...a)];
  // diagramme en forêt linéaire (SVG) : coefficient et IC95 %, trait vertical à la valeur nulle
  function forestPlot(host, rows, nul, title) {
    if (!host || !rows.length) return;
    const W = 560, rowH = 26, top = 24, left = 190, right = 20, H = top + rows.length * rowH + 40, pw = W - left - right;
    const lo = Math.min(nul, ...rows.map(r => r.lo)), hi = Math.max(nul, ...rows.map(r => r.hi)), pad = (hi - lo) * 0.08 || 1, a = lo - pad, b = hi + pad, x = v => left + (v - a) / (b - a) * pw;
    let o = '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="' + esc(title) + '" font-family="Inter, system-ui, sans-serif" font-size="11">';
    for (let k = 0; k <= 4; k++) { const v = a + (b - a) * k / 4; o += '<line x1="' + x(v) + '" x2="' + x(v) + '" y1="' + (top - 6) + '" y2="' + (H - 30) + '" stroke="#e2e8f0"/><text x="' + x(v) + '" y="' + (H - 16) + '" text-anchor="middle" fill="#64748b">' + v.toLocaleString('fr-FR', { maximumFractionDigits: 2 }) + '</text>'; }
    o += '<line x1="' + x(nul) + '" x2="' + x(nul) + '" y1="' + (top - 6) + '" y2="' + (H - 30) + '" stroke="#334155" stroke-width="1.6"/><text x="' + (left + pw / 2) + '" y="' + (H - 2) + '" text-anchor="middle" fill="#475569">' + esc(title) + '</text>';
    rows.forEach((r, i) => { const y = top + i * rowH + rowH / 2, c = r.p < 0.05 ? '#dc2626' : '#475569';
      o += '<text x="' + (left - 8) + '" y="' + (y + 4) + '" text-anchor="end" fill="#1e293b">' + esc(r.label.length > 30 ? r.label.slice(0, 29) + '…' : r.label) + '</text><line x1="' + x(r.lo) + '" x2="' + x(r.hi) + '" y1="' + y + '" y2="' + y + '" stroke="' + c + '" stroke-width="2"/><rect x="' + (x(r.b) - 4) + '" y="' + (y - 4) + '" width="8" height="8" fill="' + c + '"><title>' + esc(r.label) + ' : ' + r.b.toFixed(3) + ' [' + r.lo.toFixed(3) + ' ; ' + r.hi.toFixed(3) + ']</title></rect>'; });
    host.innerHTML = o + '</svg>';
  }
  // arbre de décision en SVG : chaque feuille occupe une colonne, les parents sont centrés sur leurs enfants
  function drawTree(host, root) {
    if (!host || !root) return;
    let leaves = 0, maxD = 0; const lay = (nd, d) => { nd.d = d; maxD = Math.max(maxD, d); if (nd.yes) { lay(nd.no, d + 1); lay(nd.yes, d + 1); nd.x = (nd.no.x + nd.yes.x) / 2; } else nd.x = leaves++; }; lay(root, 0);
    const bw = 150, bh = 46, gx = 14, gy = 70, W = Math.max(leaves * (bw + gx), bw), H = (maxD + 1) * (bh + gy) - gy + 20, X = nd => nd.x * (bw + gx) + bw / 2, Y = nd => nd.d * (bh + gy) + 10;
    const col = r => { const k = Math.min(1, r / 0.6); return 'rgb(' + Math.round(255 - 35 * k) + ',' + Math.round(255 - 150 * k) + ',' + Math.round(255 - 150 * k) + ')'; };
    let o = '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Arbre de décision illustratif" font-family="Inter, system-ui, sans-serif" font-size="11" style="min-width:' + Math.min(W, 900) + 'px">';
    const edges = nd => { if (!nd.yes) return; [[nd.no, 'non'], [nd.yes, 'oui']].forEach(([c, t]) => { o += '<line x1="' + X(nd) + '" y1="' + (Y(nd) + bh) + '" x2="' + X(c) + '" y2="' + Y(c) + '" stroke="#94a3b8"/><text x="' + ((X(nd) + X(c)) / 2 + (t === 'oui' ? 8 : -8)) + '" y="' + ((Y(nd) + bh + Y(c)) / 2) + '" text-anchor="' + (t === 'oui' ? 'start' : 'end') + '" fill="#475569">' + t + '</text>'; edges(c); }); };
    edges(root);
    const boxes = nd => { const x = X(nd) - bw / 2, y = Y(nd), pct = (nd.rate * 100).toLocaleString('fr-FR', { maximumFractionDigits: 1 }) + ' %';
      o += '<rect x="' + x + '" y="' + y + '" width="' + bw + '" height="' + bh + '" rx="6" fill="' + col(nd.rate) + '" stroke="' + (nd.yes ? '#475569' : '#1e293b') + '" stroke-width="' + (nd.yes ? 1 : 2) + '"/>';
      if (nd.yes) o += '<text x="' + X(nd) + '" y="' + (y + 17) + '" text-anchor="middle" font-weight="600" fill="#0f172a">' + esc(nd.label.length > 24 ? nd.label.slice(0, 23) + '…' : nd.label) + '</text>';
      o += '<text x="' + X(nd) + '" y="' + (y + (nd.yes ? 34 : 20)) + '" text-anchor="middle" fill="#1e293b">n = ' + nd.n + ' · ' + pct + '</text>' + (nd.yes ? '' : '<text x="' + X(nd) + '" y="' + (y + 36) + '" text-anchor="middle" fill="#64748b" font-size="10">feuille</text>');
      if (nd.yes) { boxes(nd.no); boxes(nd.yes); } };
    boxes(root); host.innerHTML = o + '</svg>';
  }
  function initForecast(F) {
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
  }
  function initHot(H) {
  if (H.length && el('cHot')) new Chart(el('cHot'), { type: 'bar', data: { labels: H.map(r => r.d), datasets: [
    { label: '4 semaines précédentes', data: H.map(r => r.p), backgroundColor: '#94a3b8' }, { label: '4 dernières semaines', data: H.map(r => r.r), backgroundColor: '#dc2626' }] },
    options: { responsive: true, maintainAspectRatio: false, scales: { x: { ticks: { maxRotation: 60, autoSkip: false }, grid: { display: false } }, y: { beginAtZero: true, ticks: { precision: 0 }, grid } } } });
  }
  function initReg(REG) {
  const T = REG.trend;
  if (T && el('cReg')) {
    const L = T.line, n = T.obs.length, X = L.map(r => r.t);
    new Chart(el('cReg'), { type: 'line', data: { datasets: [
      { label: 'PI bas', data: L.map(r => ({ x: r.t, y: Math.max(0, r.pi_lo) })), borderWidth: 0, pointRadius: 0, fill: false },
      { label: 'Prédiction 95 %', data: L.map(r => ({ x: r.t, y: r.pi_hi })), borderWidth: 0, pointRadius: 0, backgroundColor: 'rgba(15,108,189,.10)', fill: '-1' },
      { label: 'IC bas', data: L.map(r => ({ x: r.t, y: Math.max(0, r.ci_lo) })), borderWidth: 0, pointRadius: 0, fill: false },
      { label: 'IC95 % de la droite', data: L.map(r => ({ x: r.t, y: r.ci_hi })), borderWidth: 0, pointRadius: 0, backgroundColor: 'rgba(15,108,189,.28)', fill: '-1' },
      { label: 'Droite ajustée', data: L.map(r => ({ x: r.t, y: Math.max(0, r.fit) })), borderColor: '#e3742f', borderWidth: 2.5, pointRadius: 0 },
      { type: 'scatter', label: 'Cas observés', data: T.obs.map((v, i) => ({ x: i, y: v })), backgroundColor: '#1e293b', pointRadius: 3.5 }] },
      options: { responsive: true, maintainAspectRatio: false, parsing: false, interaction: { mode: 'nearest', intersect: false },
        plugins: { legend: { labels: { filter: i => !/ bas$/.test(i.text) } }, tooltip: { filter: i => !/ bas$/.test(i.dataset.label), callbacks: { title: i => L[i[0].parsed.x] ? L[i[0].parsed.x].label : '' } } },
        scales: { x: { type: 'linear', min: 0, max: L.length - 1, ticks: { maxTicksLimit: 12, callback: v => L[v] ? L[v].label : '' }, grid: { display: false } }, y: { beginAtZero: true, title: { display: true, text: 'Cas par semaine' }, grid } } } });
    const r = rng(T.res.map(v => v[0]));
    scatter('cRegRes', T.res, 'Valeurs ajustées', 'Résidus (cas)', [flat(r[0], r[1])]);
    const q = rng(T.qq.map(v => v.q)); scatter('cRegQQ', T.qq.map(v => [v.q, v.r]), 'Quantiles théoriques (loi normale)', 'Résidus studentisés', [diag(Math.min(q[0], -2), Math.max(q[1], 2))]);
  }
  const D = REG.delay;
  if (D) {
    const ov = rng(D.obs.flat()), rr = rng(D.res.map(v => v[0])), qq = rng(D.qq.map(v => v[0]));
    scatter('cDlObs', D.obs, 'Valeur prédite', REG.log ? 'ln(1 + délai) observé' : 'Délai observé (j)', [diag(ov[0], ov[1])]);
    scatter('cDlRes', D.res, 'Valeur ajustée', 'Résidu', [flat(rr[0], rr[1])]);
    scatter('cDlQQ', D.qq, 'Quantiles théoriques', 'Résidus studentisés', [diag(Math.min(qq[0], -2), Math.max(qq[1], 2))]);
    forestPlot(el('mlCoefD'), D.coef.map(c => ({ label: c.name, b: c.beta, lo: c.lo, hi: c.hi, p: c.p })), 0, REG.log ? 'Variation de ln(1 + délai)' : 'Variation du délai (jours)');
  }
  }
  function initModels(M) {
    const C = M.clf, RF = M.rf;
  if (RF) {
    if (el('cRoc')) { const ds = [{ label: 'Hasard (AUC 0,5)', data: [{ x: 0, y: 0 }, { x: 1, y: 1 }], borderColor: '#94a3b8', borderDash: [5, 5], pointRadius: 0, borderWidth: 1.5 },
        { label: 'Forêt aléatoire (hors sac)', data: RF.roc.map(v => ({ x: v[0], y: v[1] })), borderColor: '#16a34a', borderWidth: 2.5, pointRadius: 0, stepped: false }];
      if (C && C.roc) ds.push({ label: 'Régression logistique (validation croisée)', data: C.roc.map(v => ({ x: v[0], y: v[1] })), borderColor: '#0f6cbd', borderWidth: 2.5, pointRadius: 0 });
      new Chart(el('cRoc'), { type: 'line', data: { datasets: ds }, options: { responsive: true, maintainAspectRatio: false, parsing: false, scales: { x: { type: 'linear', min: 0, max: 1, title: { display: true, text: '1 − spécificité (faux positifs)' }, grid }, y: { type: 'linear', min: 0, max: 1, title: { display: true, text: 'Sensibilité' }, grid } } } }); }
    if (el('cRfCal')) new Chart(el('cRfCal'), { type: 'line', data: { datasets: [{ label: 'Calibration parfaite', data: [{ x: 0, y: 0 }, { x: 1, y: 1 }], borderColor: '#94a3b8', borderDash: [5, 5], pointRadius: 0, borderWidth: 1.5 },
      { label: 'Forêt (hors sac)', data: RF.cal.map(c => ({ x: c.pred, y: c.obs })), borderColor: '#16a34a', backgroundColor: '#16a34a', pointRadius: 4, borderWidth: 2 }] },
      options: { responsive: true, maintainAspectRatio: false, parsing: false, scales: { x: { type: 'linear', min: 0, max: 1, title: { display: true, text: 'Risque prédit moyen' }, grid }, y: { type: 'linear', min: 0, max: 1, title: { display: true, text: 'Fréquence observée' }, grid } } } });
    if (el('cRfImp')) { const sh = l => l.length > 36 ? l.slice(0, 34) + '…' : l;
      new Chart(el('cRfImp'), { type: 'bar', data: { labels: RF.imp.map(i => sh(i.label)), datasets: [{ label: 'Permutation (hausse d\'erreur)', data: RF.imp.map(i => i.perm), backgroundColor: '#7c3aed', xAxisID: 'x' }, { label: 'MDI (part d\'impureté)', data: RF.imp.map(i => i.mdi), backgroundColor: '#cbd5e1', xAxisID: 'x2' }] },
        options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, scales: { x: { position: 'bottom', title: { display: true, text: 'Permutation : hausse de l\'erreur quadratique' }, grid }, x2: { position: 'top', title: { display: true, text: 'MDI (part)' }, grid: { display: false } }, y: { grid: { display: false }, ticks: { autoSkip: false, font: { size: 11 } } } } } }); }
    if (el('cRfPD')) new Chart(el('cRfPD'), { type: 'bar', data: { labels: RF.pd.map(r => r.label.length > 28 ? r.label.slice(0, 26) + '…' : r.label), datasets: [{ label: 'Variable absente', data: RF.pd.map(r => r.absent * 100), backgroundColor: '#94a3b8' }, { label: 'Variable présente', data: RF.pd.map(r => r.present * 100), backgroundColor: '#e3742f' }] },
      options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true, title: { display: true, text: 'Risque moyen prédit (%)' }, grid }, x: { grid: { display: false } } } } });
    drawTree(el('mlTree'), RF.tree);
  }
  if (!C) return;
  if (el('cCal')) new Chart(el('cCal'), { type: 'line', data: { datasets: [
    { label: 'Calibration parfaite', data: [{ x: 0, y: 0 }, { x: 1, y: 1 }], borderColor: '#94a3b8', borderDash: [5, 5], pointRadius: 0, borderWidth: 1.5 },
    { label: 'Observé vs prédit', data: C.cal.map(c => ({ x: c.pred, y: c.obs })), borderColor: '#0f6cbd', backgroundColor: '#0f6cbd', pointRadius: 4, borderWidth: 2 }] },
    options: { responsive: true, maintainAspectRatio: false, parsing: false, scales: { x: { type: 'linear', min: 0, max: 1, title: { display: true, text: 'Risque prédit moyen' }, grid }, y: { type: 'linear', min: 0, max: 1, title: { display: true, text: 'Fréquence observée' }, grid } },
      plugins: { tooltip: { callbacks: { label: i => 'prédit ' + fr(i.parsed.x * 100) + ' % ; observé ' + fr(i.parsed.y * 100) + ' %' } } } } });
  if (el('cImp')) new Chart(el('cImp'), { type: 'bar', data: { labels: C.imp.map(i => i.label.length > 40 ? i.label.slice(0, 38) + '…' : i.label), datasets: [{ label: 'Baisse d\'AUC', data: C.imp.map(i => i.drop), backgroundColor: C.imp.map(i => i.drop > 0 ? '#7c3aed' : '#cbd5e1') }] },
    options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { title: { display: true, text: 'Baisse d\'AUC quand la variable est permutée' }, grid }, y: { grid: { display: false }, ticks: { autoSkip: false } } } } });
  const host = el('mlScen'); if (!host || !C.useful) return;
  const box = {}; const risk = el('mlRisk');
  const groups = [['age:', 'Tranche d\'âge'], ['hiv', 'VIH'], ['vac', 'Vaccination']];
  const upd = () => { let z = C.b0; C.coef.forEach(c => { if (box[c.name] && box[c.name].checked) z += c.beta; }); risk.textContent = fr(100 / (1 + Math.exp(-z)), 1) + ' %'; };
  C.coef.forEach(c => { const l = document.createElement('label'), i = document.createElement('input'); i.type = 'checkbox'; i.dataset.n = c.name; box[c.name] = i;
    i.addEventListener('change', () => { // modalités exclusives au sein d'un même facteur
      if (i.checked) { const g = groups.find(g => c.name.startsWith(g[0])); if (g) C.coef.forEach(o => { if (o.name !== c.name && o.name.startsWith(g[0])) box[o.name].checked = false; }); } upd(); });
    l.appendChild(i); l.appendChild(document.createTextNode(c.label)); host.appendChild(l); });
  upd();
  }

  // ── chargement asynchrone : chaque bloc est calculé par le service /ml/* (fonction serverless dédiée), la page reste fluide ──
  const baseQs = () => { const q = new URLSearchParams(location.search); ['ml', 'export', 'out'].forEach(k => q.delete(k)); return q; };
  const spinner = '<div class="ml-load" role="status"><span class="ml-spin"></span> Calcul en cours…</div>';
  const ctrl = {};   // une requête active par bloc : un nouveau filtre annule la précédente
  async function fetchPart(part, extra) {
    const q = baseQs(); Object.entries(extra || {}).forEach(([k, v]) => q.set(k, v));
    if (ctrl[part]) ctrl[part].abort(); const ac = ctrl[part] = new AbortController();
    const r = await fetch('/ml/' + part + '?' + q.toString(), { credentials: 'same-origin', headers: { Accept: 'application/json' }, signal: ac.signal });
    if (r.status === 401) { location.href = '/Login.php'; throw new Error('session'); }
    const j = await r.json().catch(() => ({})); if (!r.ok) throw new Error(j.error || 'Erreur ' + r.status); return j;
  }
  const info = document.getElementById('mlPeriodInfo');
  function load(part, host, init, extra, quiet) {
    if (!quiet) host.innerHTML = spinner;
    return fetchPart(part, extra).then(j => {
      if (j.meta && info) info.textContent = j.meta.n.toLocaleString('fr-FR') + ' dossiers · ' + (j.meta.from || '…') + ' → ' + (j.meta.to || '…');
      if (quiet && !j.html) { host.innerHTML = ''; return false; } host.innerHTML = j.html; try { init(j.data); } catch (e) { console.error(e); } return true; })
      .catch(e => { if (e.message === 'session' || e.name === 'AbortError') return; host.innerHTML = '<p class="ml-warn">⚠ ' + esc(e.message) + ' <button class="dv-btn dv-btn-outline" type="button">Réessayer</button></p>'; host.querySelector('button').onclick = () => load(part, host, init, extra, false); });
  }
  const sec = n => document.querySelector('[data-part="' + n + '"]');
  const mh = sec('models'), out = document.getElementById('mlModelsOut'), btn = document.getElementById('mlRun'), sel = document.getElementById('mlOut');
  let modelsShown = false;
  const runModels = cachedOnly => { btn.disabled = true; return load('models', out, d => { if (d) { modelsShown = true; initModels(d); } }, { out: sel.value, cached: cachedOnly ? '1' : '' }, cachedOnly).then(() => { btn.disabled = false; }); };
  function loadAll() {
    if (sec('forecast')) load('forecast', sec('forecast'), d => d && initForecast(d));
    if (sec('hotspots')) load('hotspots', sec('hotspots'), d => initHot(d || []));
    if (sec('regression')) load('regression', sec('regression'), initReg);
    if (mh) { const was = modelsShown; modelsShown = false; runModels(!was); }   // modèles déjà affichés : recalculés pour la nouvelle période ; sinon cache seul
  }
  if (mh) { btn.addEventListener('click', () => runModels(false)); sel.addEventListener('change', () => runModels(true)); }

  // ── barre de période : tout graphique se recalcule sans recharger la page ──
  const form = document.getElementById('mlForm'), bar = document.getElementById('mlPeriod');
  if (form && bar) {
    const fromI = form.elements.from, toI = form.elements.to, dmax = bar.dataset.max, dmin = bar.dataset.min;
    const iso = d => d.toISOString().slice(0, 10), shift = (day, n) => { const d = new Date(day + 'T00:00:00Z'); d.setUTCDate(d.getUTCDate() - n); return iso(d); };
    const mark = () => bar.querySelectorAll('[data-days]').forEach(b => { const n = +b.dataset.days, on = n === 0 ? !fromI.value && !toI.value : (fromI.value === shift(dmax, n) && !toI.value); b.classList.toggle('on', on); b.setAttribute('aria-pressed', on); });
    let t = null;
    const apply = () => {
      if (fromI.value && toI.value && fromI.value > toI.value) { [fromI.value, toI.value] = [toI.value, fromI.value]; }
      const q = new URLSearchParams(); new FormData(form).forEach((v, k) => { if (v !== '') q.set(k, v); });
      history.replaceState(null, '', location.pathname + (q.toString() ? '?' + q.toString() : '')); mark(); loadAll();
    };
    const later = () => { clearTimeout(t); t = setTimeout(apply, 350); };
    bar.querySelectorAll('[data-days]').forEach(b => b.addEventListener('click', () => { const n = +b.dataset.days; fromI.value = n ? shift(dmax, n) : ''; toI.value = ''; apply(); }));
    form.addEventListener('submit', e => { e.preventDefault(); apply(); });
    bar.addEventListener('change', later);   // les dates sont hors du <form> dans le DOM (attribut form=) : l'événement ne remonte pas jusqu'à lui
    form.addEventListener('change', e => { if (e.target.id === 'region') { form.submit(); return; } later(); });   // la région change la liste des districts : rechargement
    fromI.min = toI.min = dmin; fromI.max = toI.max = dmax; mark();
  }
  loadAll();
})();
