    <button class="btn-scroll-top" id="dvScrollTop" title="Retour en haut"><i class="bi bi-chevron-up"></i></button>
    </div><!-- /.dv-content -->
    <footer class="dv-footer">
        <div class="dv-footer-brand">
            <img src="sary/logo-ministere-sante.jpg" alt="Logo Ministère de la Santé">
            <div class="dv-footer-text">&copy;<span id="dvYear"></span> Ministère de la Santé Publique de Madagascar<br>Direction de la Veille Sanitaire, de la Surveillance Épidémiologique et Riposte</div>
        </div>
    </footer>
</div>
<script>
(function(){
  document.getElementById('dvYear').textContent = new Date().getFullYear();
  var html=document.documentElement,btn=document.getElementById('dvThemeBtn'),icon=document.getElementById('dvThemeIcon');
  function setIcon(t){icon.className=t==='dark'?'bi bi-sun':'bi bi-moon-stars';}
  var saved='light';try{saved=localStorage.getItem('dvsser-theme')||'light';}catch(e){}
  html.setAttribute('data-theme',saved);setIcon(saved);
  btn.addEventListener('click',function(){var n=html.getAttribute('data-theme')==='light'?'dark':'light';html.setAttribute('data-theme',n);try{localStorage.setItem('dvsser-theme',n);}catch(e){}setIcon(n);window.dispatchEvent(new Event('themechange'));});
  var sb=document.getElementById('dvSidebar'),ov=document.getElementById('dvOverlay'),hb=document.getElementById('dvHamburger');
  if(hb)hb.addEventListener('click',function(){sb.classList.toggle('open');ov.classList.toggle('open');});
  if(ov)ov.addEventListener('click',function(){sb.classList.remove('open');ov.classList.remove('open');});

  // ── Masquer le loader global après chargement DOM ──
  (function(){
    var loader = document.getElementById('dvGlobalLoader');
    if(loader){ loader.style.display = 'none'; }
    // Bouton retour en haut
    var btn = document.getElementById('dvScrollTop');
    if(btn){
      window.addEventListener('scroll', function(){
        btn.classList.toggle('show', window.scrollY > 300);
      }, {passive:true});
      btn.addEventListener('click', function(){
        window.scrollTo({top:0, behavior:'smooth'});
      });
    }
    // Recherche rapide dans les tableaux (data-table-search)
    document.querySelectorAll('.dv-table-search').forEach(function(input){
      var table = input.closest('.dv-card')?.querySelector('table.dv-table');
      if(!table) return;
      var rows = table.querySelectorAll('tbody tr');
      input.addEventListener('keyup', function(){
        var term = input.value.toLowerCase();
        rows.forEach(function(row){
          var text = row.textContent.toLowerCase();
          row.style.display = text.includes(term) ? '' : 'none';
        });
      });
    });
  })();
</script>
</body>
</html>
