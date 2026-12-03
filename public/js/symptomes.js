/* Page « Symptômes & profil clinique » : onglets, graphiques, carte par district (agrégats), export PDF. */
(function () {
  'use strict';
  const S = window.SYMP, $ = (s, r) => (r || document).querySelector(s);
  const css = n => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
  const BLUE = css('--primary') || '#0f6cbd', GREY = '#94a3b8';
  const PAL = p => p >= 60 ? '#dc2626' : p >= 30 ? '#f97316' : p >= 10 ? '#3b82f6' : '#94a3b8';

  // ── Onglets ──
  const tabs = $('#syTabs');
  function show(id) {
    tabs.querySelectorAll('button').forEach(b => b.setAttribute('aria-selected', String(b.dataset.t === id)));
    document.querySelectorAll('.sy-sec').forEach(s => s.classList.toggle('on', s.id === 'sy-' + id));
    if (window.Chart) { setTimeout(() => Object.values(Chart.instances).forEach(c => c.resize()), 30); }
    if (id === 'map' && window.__syMap) { setTimeout(() => window.__syMap.invalidateSize(), 50); }
    try { history.replaceState(null, '', '#' + id); } catch (e) { /* ignore */ }
  }
  tabs.addEventListener('click', e => { const b = e.target.closest('button[data-t]'); if (b) show(b.dataset.t); });
  const h0 = (location.hash || '').slice(1); if (h0 && $('#sy-' + h0)) { show(h0); }

  // ── Graphiques (valeurs réelles) ──
  const mk = (id, cfg) => { const el = $(id); if (el && window.Chart) { new Chart(el, cfg); } };
  const freq = S.frequency.filter(f => !f.cell.sup && f.cell.k > 0).slice(0, 14);
  mk('#cFreq', { type: 'bar', data: { labels: freq.map(f => f.label), datasets: [
    { label: '% des dossiers avec description', data: freq.map(f => f.cell.pct), backgroundColor: freq.map(f => PAL(f.cell.pct)), borderRadius: 4 },
  ] }, options: { indexAxis: 'y', maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { afterLabel: c => { const f = freq[c.dataIndex].cell; return f.k + '/' + f.n + ' · IC95 % ' + f.lo + '–' + f.hi; } } } }, scales: { x: { min: 0, max: 100, title: { display: true, text: '% (mentions dans le texte clinique — borne basse)' } } } } });
  const d = S.chrono.onset_notif;
  if (d.bins.length) {
    mk('#cDelay', { type: 'bar', data: { labels: d.bins.map(b => b.label), datasets: [{ label: '%', data: d.bins.map(b => b.cell.sup ? null : b.cell.pct), backgroundColor: ['#34d399', '#22c55e', '#facc15', '#f97316', '#dc2626'], borderRadius: 4 }] },
      options: { maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { min: 0, title: { display: true, text: '% des délais valides' } } } } });
  } else { const c = $('#cDelay'); if (c) c.parentNode.innerHTML = '<p class="muted">Effectifs insuffisants.</p>'; }
  const cv = S.chrono.onset_curve;
  mk('#cOnset', { type: 'bar', data: { labels: cv.map(x => x.week), datasets: [{ label: 'Dossiers', data: cv.map(x => x.k), backgroundColor: '#6366f1', borderRadius: 3 }] },
    options: { maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, title: { display: true, text: 'Dossiers par semaine de début des signes' } } } } });

  // ── Carte (agrégats par district ; clé stable = nom normalisé) ──
  const key = s => (s || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '');
  const mapEl = $('#syMap');
  if (mapEl && window.L) {
    const DATA = {}; S.map.districts.forEach(x => { DATA[x.key] = x; });
    const map = L.map(mapEl, { zoomSnap: .25 }).setView([-19, 46.5], 5.5); window.__syMap = map;
    L.tileLayer(window.SYMP_TILES, { attribution: '© OpenStreetMap, © CARTO', maxZoom: 18 }).addTo(map);
    const COL = ['#fde68a', '#fbbf24', '#f97316', '#dc2626', '#7f1d1d'];
    const col = p => p == null ? '#e5e7eb' : COL[Math.min(4, Math.floor(p / 20))];
    fetch('Districts.geojson').then(r => r.json()).then(g => {
      const l = L.geoJSON(g, {
        style: f => { const x = DATA[key(f.properties.NAME_3)]; return { fillColor: col(x && !x.sup ? x.pct : null), weight: .6, color: '#64748b', fillOpacity: .85 }; },
        onEachFeature: (f, ly) => { const x = DATA[key(f.properties.NAME_3)];
          ly.bindTooltip('<b>' + f.properties.NAME_3 + '</b><br>' + (!x ? 'Aucun dossier décrit' : S.map.label + ' : ' + x.pct + ' % (' + x.k + '/' + x.n + ')')); } }).addTo(map);
      map.fitBounds(l.getBounds());
      const lg = L.control({ position: 'bottomright' }); lg.onAdd = () => { const dv = L.DomUtil.create('div', 'dv-card'); dv.style.padding = '8px'; dv.style.fontSize = '.75rem';
        dv.innerHTML = '<b>' + S.map.label + '</b><br>' + COL.map((c, i) => '<span style="background:' + c + ';display:inline-block;width:14px;height:10px"></span> ' + i * 20 + '–' + (i + 1) * 20 + ' %').join('<br>') + '<br><span style="background:#e5e7eb;display:inline-block;width:14px;height:10px"></span> masqué / aucun'; return dv; };
      lg.addTo(map);
    }).catch(() => { mapEl.innerHTML = '<p class="muted" style="padding:20px">Fond de carte indisponible.</p>'; });
  }

  // ── Export PDF : tout le rapport (filtres, date, avertissement), journalisé côté serveur ──
  const msg = $('#syMsg');
  $('#syPdf').addEventListener('click', async () => {
    const root = $('#syReport'), btn = $('#syPdf'); btn.disabled = true; msg.textContent = 'Génération du PDF…';
    const prev = (document.querySelector('.sy-sec.on') || {}).id;
    try {
      root.classList.add('sy-all'); await new Promise(r => setTimeout(r, 400));
      const canvas = await html2canvas(root, { scale: 1.5, backgroundColor: '#ffffff', useCORS: true, ignoreElements: el => el.id === 'syTabs' || (el.id === 'syMap') });
      const { jsPDF } = window.jspdf, pdf = new jsPDF({ unit: 'pt', format: 'a4' });
      const W = pdf.internal.pageSize.getWidth(), H = pdf.internal.pageSize.getHeight(), m = 24, w = W - 2 * m, ratio = w / canvas.width, pageH = (H - 2 * m) / ratio;
      for (let y = 0, p = 0; y < canvas.height; y += pageH, p++) {
        const part = document.createElement('canvas'); part.width = canvas.width; part.height = Math.min(pageH, canvas.height - y);
        part.getContext('2d').drawImage(canvas, 0, y, canvas.width, part.height, 0, 0, canvas.width, part.height);
        if (p) pdf.addPage(); pdf.addImage(part.toDataURL('image/jpeg', .92), 'JPEG', m, m, w, part.height * ratio);
      }
      pdf.save('symptomes_profil_clinique_' + new Date().toISOString().slice(0, 10) + '.pdf');
      fetch(window.SYMP_LOG, { credentials: 'same-origin' }).catch(() => {});
      msg.textContent = 'PDF généré (la carte interactive n’est pas incluse).';
    } catch (e) { msg.textContent = 'Échec de la génération du PDF.'; console.error(e); }
    finally { root.classList.remove('sy-all'); btn.disabled = false; if (prev) show(prev.replace('sy-', '')); }
  });
})();
