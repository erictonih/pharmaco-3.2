/* Diagramme en forêt (SVG, échelle logarithmique) : OR et IC95 % des comparaisons les plus significatives. */
(function () {
  'use strict';
  const rows = window.STAT_ROWS || [], host = document.getElementById('stForest');
  if (!host) return;
  if (!rows.length) { host.innerHTML = '<p class="muted">Aucune comparaison à tracer.</p>'; return; }
  const W = 980, rowH = 28, top = 34, left = 270, right = 190, H = top + rows.length * rowH + 44, plotW = W - left - right;
  const MIN = 0.05, MAX = 50, lg = v => Math.log(Math.min(MAX, Math.max(MIN, v))), x = v => left + (lg(v) - Math.log(MIN)) / (Math.log(MAX) - Math.log(MIN)) * plotW;
  const esc = s => String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmt = v => v >= 1000 ? '> 1000' : v.toLocaleString('fr-FR', { maximumFractionDigits: 2, minimumFractionDigits: 2 });
  const fp = p => p < 0.001 ? '< 0,001' : p.toLocaleString('fr-FR', { maximumFractionDigits: 3, minimumFractionDigits: 3 });
  let s = '<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Diagramme en forêt des odds ratios" font-family="Inter, system-ui, sans-serif" font-size="12">';
  [0.1, 0.2, 0.5, 1, 2, 5, 10, 20].forEach(t => {
    s += '<line x1="' + x(t) + '" x2="' + x(t) + '" y1="' + (top - 6) + '" y2="' + (H - 36) + '" stroke="' + (t === 1 ? '#334155' : '#e2e8f0') + '" stroke-width="' + (t === 1 ? 1.6 : 1) + '"' + (t === 1 ? '' : ' stroke-dasharray="3 3"') + '/>';
    s += '<text x="' + x(t) + '" y="' + (H - 20) + '" text-anchor="middle" fill="#64748b">' + t.toLocaleString('fr-FR') + '</text>';
  });
  s += '<text x="' + (left + plotW / 2) + '" y="' + (H - 4) + '" text-anchor="middle" fill="#475569">Odds ratio (échelle logarithmique) — 1 = pas d\'association</text>';
  s += '<text x="' + left + '" y="16" fill="#475569" font-weight="600" text-anchor="start">← moins d\'événements chez les exposés</text><text x="' + (left + plotW) + '" y="16" fill="#475569" font-weight="600" text-anchor="end">plus d\'événements chez les exposés →</text>';
  s += '<text x="' + (W - right + 10) + '" y="' + (top - 10) + '" fill="#475569" font-weight="600">OR (IC95 %) ; p</text>';
  rows.forEach((r, i) => {
    const y = top + i * rowH + rowH / 2, col = !r.sig ? '#94a3b8' : (r.or > 1 ? '#dc2626' : '#16a34a');
    if (i % 2 === 0) s += '<rect x="0" y="' + (y - rowH / 2) + '" width="' + W + '" height="' + rowH + '" fill="#f8fafc"/>';
    s += '<text x="' + (left - 10) + '" y="' + (y + 4) + '" text-anchor="end" fill="#0f172a">' + esc(r.label.length > 38 ? r.label.slice(0, 37) + '…' : r.label) + '</text>';
    s += '<line x1="' + x(r.lo) + '" x2="' + x(r.hi) + '" y1="' + y + '" y2="' + y + '" stroke="' + col + '" stroke-width="2"/>';
    if (r.lo < MIN) s += '<path d="M' + (x(MIN) + 6) + ' ' + (y - 4) + ' L' + x(MIN) + ' ' + y + ' L' + (x(MIN) + 6) + ' ' + (y + 4) + '" fill="none" stroke="' + col + '"/>';
    if (r.hi > MAX) s += '<path d="M' + (x(MAX) - 6) + ' ' + (y - 4) + ' L' + x(MAX) + ' ' + y + ' L' + (x(MAX) - 6) + ' ' + (y + 4) + '" fill="none" stroke="' + col + '"/>';
    s += '<rect x="' + (x(r.or) - 5) + '" y="' + (y - 5) + '" width="10" height="10" fill="' + col + '"><title>' + esc(r.label) + ' : ' + r.a + '/' + r.n1 + ' exposés vs ' + r.c + '/' + r.n0 + ' non exposés</title></rect>';
    s += '<text x="' + (W - right + 10) + '" y="' + (y + 4) + '" fill="#334155">' + fmt(r.or) + ' (' + fmt(r.lo) + '–' + fmt(r.hi) + ') ; p ' + fp(r.p) + '</text>';
  });
  host.innerHTML = s + '</svg>';
})();
