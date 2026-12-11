/* Cartes DVSSER : fond noir (CARTO dark_all), centrées sur Madagascar, taille ajustable.
   DVMap.create(elementId, tileUrl, {id, wideTarget}) -> carte Leaflet. Taille mémorisée (localStorage, facultatif). */
(function () {
  'use strict';
  const BOUNDS = [[-25.9, 43.1], [-11.8, 50.6]];            // Madagascar (îles proches comprises)
  const SIZES = [['Petite', 360], ['Moyenne', 520], ['Grande', 720], ['Très grande', 900]];
  const store = { get(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set(k, v) { try { localStorage.setItem(k, v); } catch (e) {} } };
  const clamp = h => Math.max(260, Math.min(Math.round(window.innerHeight * 0.92), Math.round(h)));

  function create(el, tileUrl, opt) {
    opt = opt || {}; el = typeof el === 'string' ? document.getElementById(el) : el;
    const key = 'dvmap.h.' + (opt.id || el.id || 'map');
    // habillage : carte noire + barre d'outils + poignée de redimensionnement
    const card = el.closest('.dv-card') || el.parentElement; card.classList.add('dvmap-card'); card.removeAttribute('style'); card.style.padding = '0';
    el.classList.add('dvmap');
    const bar = document.createElement('div'); bar.className = 'dvmap-bar'; bar.innerHTML = '<span class="lab">Taille de la carte :</span>';
    const grip = document.createElement('div'); grip.className = 'dvmap-grip'; grip.tabIndex = 0; grip.setAttribute('role', 'separator'); grip.setAttribute('aria-orientation', 'horizontal'); grip.setAttribute('aria-label', 'Ajuster la hauteur de la carte (glisser, ou flèches haut/bas)'); grip.title = 'Glisser pour ajuster la hauteur';
    card.insertBefore(bar, el); el.after(grip);
    const map = L.map(el, { zoomSnap: .25, zoomControl: true, maxBoundsViscosity: .6 });
    L.tileLayer(tileUrl, { attribution: '© OpenStreetMap, © CARTO', maxZoom: 18, subdomains: 'abcd' }).addTo(map);
    const center = () => { map.invalidateSize(); map.setMinZoom(Math.max(3, map.getBoundsZoom(BOUNDS) - 1)); map.fitBounds(BOUNDS, { padding: [6, 6] }); };
    let t; const later = () => { clearTimeout(t); t = setTimeout(() => map.invalidateSize(), 60); };
    const setH = (h, recenter) => { h = clamp(h); el.style.height = h + 'px'; store.set(key, String(h)); bar.querySelectorAll('button[data-h]').forEach(b => b.setAttribute('aria-pressed', String(+b.dataset.h === h))); recenter ? center() : later(); };
    SIZES.forEach(([lab, h]) => { const b = document.createElement('button'); b.type = 'button'; b.textContent = lab; b.dataset.h = h; b.addEventListener('click', () => setH(h, true)); bar.appendChild(b); });
    bar.insertAdjacentHTML('beforeend', '<span class="sp"></span>');
    const add = (label, fn, title) => { const b = document.createElement('button'); b.type = 'button'; b.textContent = label; if (title) b.title = title; b.addEventListener('click', () => fn(b)); bar.appendChild(b); return b; };
    add('Recentrer sur Madagascar', center);
    if (opt.onWide) { let wide = false; add('Pleine largeur', b => { wide = !wide; b.setAttribute('aria-pressed', String(wide)); opt.onWide(wide); setTimeout(center, 80); }); }
    if (card.requestFullscreen) { add('Plein écran', () => { document.fullscreenElement ? document.exitFullscreen() : card.requestFullscreen().catch(() => {}); }); }
    document.addEventListener('fullscreenchange', () => setTimeout(center, 120));
    // poignée : glisser (souris / tactile) ou clavier
    grip.addEventListener('pointerdown', e => {
      e.preventDefault(); grip.setPointerCapture(e.pointerId); const y0 = e.clientY, h0 = el.offsetHeight;
      const mv = ev => setH(h0 + ev.clientY - y0, false), up = () => { grip.removeEventListener('pointermove', mv); grip.removeEventListener('pointerup', up); center(); };
      grip.addEventListener('pointermove', mv); grip.addEventListener('pointerup', up);
    });
    grip.addEventListener('keydown', e => { if (e.key === 'ArrowDown' || e.key === 'ArrowUp') { e.preventDefault(); setH(el.offsetHeight + (e.key === 'ArrowDown' ? 40 : -40), true); } });
    window.addEventListener('resize', () => { clearTimeout(t); t = setTimeout(center, 150); });
    setH(+store.get(key) || +(opt.height || 520), false); center();
    map.dvCenter = center; map.dvBounds = BOUNDS;
    return map;
  }
  window.DVMap = { create, BOUNDS };
})();
