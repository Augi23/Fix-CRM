<?php
/**
 * SKLAD → PRODUKTY → FOTKY MODELŮ.
 * Hromadné přiřazení studiové fotky na úrovni MODEL + BARVA. Jedna fotka „MacBook Pro 16
 * Space Gray" pokryje všechny takové kusy (i budoucí naskladněné) — produkt bez vlastní
 * studiovky ji ve feedu zdědí (productModelKey / crmModelPhotoMap). Šetří klikání u 400+ kusů.
 * Per-produkt studiovka v Galerii (products.php) má vždy přednost.
 */
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'includes/header.php';
ensureProductsTable();
ensureProductsCrmColumns();
ensureModelPhotosTable();
ensureSkladBranchSchema();
$_GET['branch'] = (string)getDefaultBranchId();  // Fotky modelů = nástroj Karlína (e-shop) → pobočkový pruh vždy Karlín

if (!crmCanManageProducts()) {
    echo '<div class="container my-5"><div class="alert alert-danger">Nedostatečná oprávnění.</div></div>';
    require_once 'includes/footer.php';
    exit;
}
$CSRF = $_SESSION['csrf_token'] ?? '';
?>
<div class="container-fluid py-4">
    <?php $procurementBadgeCount = 0; require 'includes/inventory_tabs.php'; ?>

    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <div>
            <h4 class="mb-1"><i class="fas fa-images me-2"></i>Studiové fotky modelů</h4>
            <div id="mpIntro" class="text-white-50 small" style="max-width:640px">
                Přehled pokrytí + hromadné nahrání: <strong>jedna</strong> studiová fotka pro model + barvu
                se přiřadí <strong>všem</strong> kusům toho modelu (i budoucím) a zobrazí se jako hlavní obrázek
                na e-shopu i v Meta/Google katalogu. <span class="text-white-75">Totéž jde i přímo u produktu —
                Galerie → zaškrtni „použít pro celý model".</span>
            </div>
        </div>
        <a href="products.php" class="btn btn-outline-light btn-sm"><i class="fas fa-arrow-left me-1"></i>Zpět na Produkty</a>
    </div>

    <div id="mpWrap" class="afx-on-dark"><!-- tmavý ostrůvek i ve světlém vzhledu (viz liquid-glass.css) -->
    <!-- Coverage přehled -->
    <div id="mpStats" class="row g-2 mb-3"></div>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <div class="btn-group btn-group-sm" role="group" aria-label="Filtr pokrytí">
            <button type="button" class="btn btn-outline-light active" aria-pressed="true" data-filter="all">Vše</button>
            <button type="button" class="btn btn-outline-light" aria-pressed="false" data-filter="missing">Jen bez fotky</button>
            <button type="button" class="btn btn-outline-light" aria-pressed="false" data-filter="covered">Jen s fotkou</button>
        </div>
        <input type="text" id="mpSearch" class="form-control form-control-sm bg-dark text-white border-secondary"
               placeholder="Hledat model…" style="max-width:260px">
        <span id="mpToast" class="small text-info ms-auto"></span>
    </div>

    <div id="mpGrid" class="row g-3">
        <div class="col-12 text-center text-white-50 py-5"><span class="spinner-border spinner-border-sm me-2"></span>Načítám modely…</div>
    </div>
    </div><!-- /mpWrap -->
</div>

<style>
/* plné (neprůhledné) karty — animované pozadí shellu skrz ně nesmí prosvítat */
#mpGrid .mp-card{background:#111419;border:1px solid rgba(255,255,255,.09);border-radius:14px;padding:12px;height:100%;display:flex;flex-direction:column;gap:10px;box-shadow:0 4px 18px rgba(0,0,0,.45)}
.mp-thumb{width:100%;aspect-ratio:1/1;border-radius:10px;background:#fff center/contain no-repeat;display:flex;align-items:center;justify-content:center;overflow:hidden}
.mp-thumb.empty{background:#1a1e26;color:rgba(255,255,255,.62);font-size:.8rem}
#mpGrid .mp-card.covered{border-color:rgba(52,199,89,.5)}
/* klidné neprůhledné podklady i pod přehledem a filtry */
#mpStats .glass-panel{background:#111419 !important;border-color:rgba(255,255,255,.08) !important}
#mpWrap{background:rgba(10,12,16,.72);border:1px solid rgba(255,255,255,.06);border-radius:18px;padding:18px 18px 6px}
/* světlý vzhled: obal je tmavý ostrůvek (.afx-on-dark) — plný podklad, ať přes
   72% závoj neprosvítá světlá stránka a z panelu není šedivá plocha */
html[data-lg-theme="light"] #mpWrap{background:#0c0e12;border-color:rgba(0,0,0,.14)}
/* Ostrůvek je tmavý v obou vzhledech → stejná pravidla pro oba (#mpWrap přebije v2 i
   liquid-glass .btn-outline-light s !important, kde aktivní filtr vypadal jako neaktivní).
   Hodnoty = světlý ostrůvek z liquid-glass.css, ať oba vzhledy vypadají stejně. */
#mpWrap .btn-group>.btn-outline-light{background:rgba(255,255,255,.05) !important;border:1px solid rgba(255,255,255,.14) !important;color:rgba(255,255,255,.72) !important;box-shadow:none !important}
#mpWrap .btn-group>.btn-outline-light:hover{background:rgba(255,255,255,.10) !important;color:#fff !important}
#mpWrap .btn-group>.btn-outline-light.active{background:rgba(255,255,255,.16) !important;border-color:rgba(255,255,255,.32) !important;color:#fff !important;font-weight:600}
#mpWrap .btn-group>.btn-outline-light:focus-visible{outline:2px solid #fff;outline-offset:-4px}
/* tlumené popisky (karty, statistiky, prázdný stav): v2 --fg3 = .42 → 4,09 : 1 → .55 (≈ 6 : 1) */
#mpWrap .text-white-50{color:rgba(255,255,255,.55) !important}
/* úvodní text nad ostrůvkem leží přímo na stránce: tmavý 4,02 / světlý 3,88 : 1 → ≥ 4,5 */
#mpIntro{color:rgba(255,255,255,.62) !important}
html[data-lg-theme="light"] #mpIntro{color:rgba(0,0,0,.64) !important}
/* Telefon: filtry se z ostrůvku nevešly (v tmavém přetékaly za okraj obrazovky) — v obou vzhledech */
@media (max-width:480px){
  #mpWrap{padding:12px 12px 4px}
  #mpWrap .btn-group{width:100%}
  #mpWrap .btn-group>.btn{flex:1 1 0;min-width:0;white-space:normal !important;line-height:1.15 !important;font-size:14px !important;padding:6px 6px !important}
  #mpWrap #mpSearch{max-width:none !important;flex:1 1 100%}
}
/* Dotykové cíle ≥ 44 px (telefon / hrubý ukazatel) */
@media (max-width:480px), (pointer:coarse){
  #mpWrap .btn-group>.btn,
  #mpGrid .mp-card .btn{min-height:44px !important;display:inline-flex;align-items:center;justify-content:center}
  #mpGrid .mp-card .mp-clear{min-width:44px}
}
.mp-badge-count{font-variant-numeric:tabular-nums}
</style>

<script>
(function(){
  var CSRF = '<?php echo $CSRF; ?>';
  var grid = document.getElementById('mpGrid');
  var statsEl = document.getElementById('mpStats');
  var toast = document.getElementById('mpToast');
  var DATA = [], filter = 'all', q = '';

  // Escapování do HTML — g.label i samples pochází z products.color/title (import/uživatel),
  // takže se nesmí vkládat do innerHTML syrově (jinak stored XSS v adminské session).
  function esc(s){ return String(s==null?'':s).replace(/[&<>"']/g, function(c){
    return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }

  function say(m, ok){ toast.textContent = m || ''; toast.className = 'small ms-auto ' + (ok===false?'text-warning':'text-info'); }

  function stat(label, val, cls){
    return '<div class="col-6 col-md-3 col-lg-2"><div class="glass-panel p-2 text-center h-100">'+
      '<div class="h4 mb-0 '+(cls||'')+'">'+val+'</div><div class="small text-white-50">'+label+'</div></div></div>';
  }
  function renderStats(s){
    if(!s){ statsEl.innerHTML=''; return; }
    statsEl.innerHTML =
      stat('Produktů', s.products_total) +
      stat('Pokryto fotkou', s.products_covered, 'text-success') +
      stat('Skupin modelů', s.groups_total) +
      stat('Skupin s fotkou', s.groups_covered, 'text-success') +
      stat('Bez modelu', s.products_no_key, s.products_no_key? 'text-warning':'') +
      stat('Vlastní studiovka', s.products_own);
  }

  function card(g){
    var codeName = g.model_key;
    var covered = !!g.current_url;
    var samples = (g.samples||[]).map(function(t){return t;}).join('\n');
    var thumb = covered
      ? '<div class="mp-thumb" style="background-image:url(\''+g.current_url.replace(/'/g,"%27")+'\')"></div>'
      : '<div class="mp-thumb empty">bez fotky</div>';
    return ''+
    '<div class="col-6 col-md-4 col-lg-3 mp-col" data-key="'+encodeURIComponent(g.model_key)+'">'+
      '<div class="mp-card '+(covered?'covered':'')+'">'+
        thumb+
        '<div>'+
          '<div class="fw-semibold text-white" style="line-height:1.2">'+esc(g.label)+'</div>'+
          '<div class="small text-white-50" title="'+esc(samples)+'">'+
            '<span class="mp-badge-count">'+g.count+'</span> ks'+(g.in_stock?(' · '+g.in_stock+' skladem'):'')+
            (g.has_color?'':' · <span class="text-warning">bez barvy</span>')+
          '</div>'+
        '</div>'+
        '<div class="mt-auto d-flex gap-2">'+
          '<label class="btn btn-sm btn-primary flex-grow-1 mb-0">'+
            '<i class="fas fa-upload me-1"></i>'+(covered?'Změnit':'Nahrát')+
            '<input type="file" accept="image/*" hidden class="mp-file">'+
          '</label>'+
          (covered?'<button class="btn btn-sm btn-outline-danger mp-clear" title="Odebrat fotku"><i class="fas fa-trash"></i></button>':'')+
        '</div>'+
      '</div>'+
    '</div>';
  }

  function apply(){
    var html = DATA.filter(function(g){
      if(filter==='missing' && g.current_url) return false;
      if(filter==='covered' && !g.current_url) return false;
      if(q && (g.label+' '+g.model_key).toLowerCase().indexOf(q)<0) return false;
      return true;
    }).map(card).join('');
    grid.innerHTML = html || '<div class="col-12 text-center text-white-50 py-5">Nic k zobrazení.</div>';
  }

  function load(){
    fetch('api/model_photos.php?action=groups', {credentials:'same-origin'})
      .then(function(r){return r.json();})
      .then(function(d){
        if(!d.success){ grid.innerHTML='<div class="col-12 text-danger">'+(d.message||'Chyba')+'</div>'; return; }
        DATA = d.groups||[]; renderStats(d.stats); apply();
      })
      .catch(function(e){ grid.innerHTML='<div class="col-12 text-danger">Chyba načtení: '+e+'</div>'; });
  }

  // upload fotky → set do knihovny
  function upload(col, file){
    var key = decodeURIComponent(col.getAttribute('data-key'));
    say('Nahrávám '+key+'…');
    var fd = new FormData();
    fd.append('image', file);
    fd.append('code', key);              // upload endpoint si název sanitizuje sám
    fd.append('variant', 'model');
    fd.append('keep_alpha', '1');        // studiová fotka bez pozadí = PNG s průhledností
    fd.append('csrf_token', CSRF);
    fetch('api/upload_product_image.php', {method:'POST', body:fd, credentials:'same-origin'})
      .then(function(r){return r.json();})
      .then(function(u){
        if(!u.success) throw new Error(u.message||'upload selhal');
        var f2 = new FormData();
        f2.append('action','set'); f2.append('model_key', key);
        f2.append('studio_url', u.url); f2.append('csrf_token', CSRF);
        return fetch('api/model_photos.php', {method:'POST', body:f2, credentials:'same-origin'}).then(function(r){return r.json();});
      })
      .then(function(s){
        if(!s.success) throw new Error(s.message||'uložení selhalo');
        var g = DATA.find(function(x){return x.model_key===key;});
        if(g){ g.current_url = s.studio_url + '?t=' + Date.now(); }
        apply(); say('Uloženo: '+key, true);
      })
      .catch(function(e){ say('Chyba: '+e.message, false); });
  }
  function clear(col){
    var key = decodeURIComponent(col.getAttribute('data-key'));
    if(!confirm('Odebrat studiovou fotku modelu „'+key+'"?')) return;
    var fd = new FormData();
    fd.append('action','clear'); fd.append('model_key', key); fd.append('csrf_token', CSRF);
    fetch('api/model_photos.php', {method:'POST', body:fd, credentials:'same-origin'})
      .then(function(r){return r.json();})
      .then(function(s){
        if(!s.success) throw new Error(s.message||'chyba');
        var g = DATA.find(function(x){return x.model_key===key;});
        if(g){ g.current_url=''; }
        apply(); say('Odebráno: '+key, true);
      })
      .catch(function(e){ say('Chyba: '+e.message, false); });
  }

  grid.addEventListener('change', function(e){
    if(e.target.classList.contains('mp-file') && e.target.files[0]){
      upload(e.target.closest('.mp-col'), e.target.files[0]);
      e.target.value = '';   // umožní re-výběr téhož souboru po chybě (jinak 'change' znovu nevyskočí)
    }
  });
  grid.addEventListener('click', function(e){
    var b = e.target.closest('.mp-clear');
    if(b) clear(b.closest('.mp-col'));
  });
  document.querySelectorAll('[data-filter]').forEach(function(btn){
    btn.addEventListener('click', function(){
      document.querySelectorAll('[data-filter]').forEach(function(x){x.classList.remove('active');x.setAttribute('aria-pressed','false');});
      btn.classList.add('active'); btn.setAttribute('aria-pressed','true'); filter = btn.getAttribute('data-filter'); apply();
    });
  });
  document.getElementById('mpSearch').addEventListener('input', function(){ q=this.value.trim().toLowerCase(); apply(); });

  load();
})();
</script>

<?php require_once 'includes/footer.php'; ?>
