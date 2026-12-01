<?php
/**
 * ZÁKAZNICKÝ DISPLEJ — celoobrazovková stránka pro druhý monitor na recepci.
 *
 * Otevírá se s tokenem pobočky: display.php?token=... (URL dá tlačítko 🖥️
 * v horní liště CRM). Displej NEMÁ zaměstnaneckou session — jen token, přes
 * který umí číst svůj stav, číst produkty pro reklamu a odeslat formulář.
 *
 * Stavy (řídí obsluha přes api/customer_display.php):
 *   idle        — logo + rotující produkty z e-shopu (reklama)
 *   client_form — klient sám vyplní své údaje (propíší se obsluze do zakázky)
 *   cart        — položky a součet z pokladny (živě)
 *   receipt     — zaplaceno: částka + vráceno
 *
 * ?preview=idle|client_form|cart|receipt — statická ukázka s DEMO daty (bez DB),
 * slouží jen k vývoji/náhledu vzhledu; nikdy nezobrazuje ostrá data.
 */
$preview = isset($_GET['preview']) ? (string)$_GET['preview'] : '';
$bootToken = '';
if ($preview === '') {
    require_once 'includes/config.php';
    require_once 'includes/functions.php';
    ensureCustomerDisplayTable();
    $bootToken = trim((string)($_GET['token'] ?? ''));
    $ok = false;
    if (preg_match('/^[a-f0-9]{32,64}$/', $bootToken)) {
        $sel = $pdo->prepare("SELECT branch_id FROM customer_display WHERE token = ?");
        $sel->execute([$bootToken]);
        $ok = (bool)$sel->fetch();
    }
    if (!$ok) { http_response_code(403); echo 'Neplatný odkaz displeje.'; exit; }
}
?>
<!DOCTYPE html>
<html lang="cs">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>AppleFix</title>
<style>
  :root {
    --bg: #08090c; --panel: #101319; --line: rgba(255,255,255,.08);
    --txt: #f2f4f8; --dim: #8b93a1; --cyan: #2ed0eb; --blue: #0a84ff;
    --green: #35d07f;
  }
  * { margin: 0; padding: 0; box-sizing: border-box; }
  html, body { height: 100%; }
  body {
    background: var(--bg); color: var(--txt); overflow: hidden;
    font-family: -apple-system, BlinkMacSystemFont, "SF Pro Display", "Segoe UI", Roboto, sans-serif;
    cursor: none;
  }
  .view { position: absolute; inset: 0; display: none; }
  .view.on { display: flex; }

  /* ── značka ── */
  .brand { font-weight: 900; font-style: italic; letter-spacing: -.02em; }
  .brand .fx { color: var(--cyan); }

  /* ── IDLE: oficiální logo v rohu + velká reklama na středu ── */
  /* POZOR: žádné position:relative — přepsalo by .view { position:absolute; inset:0 }
     a sekce by se smrskla na nulovou výšku (karta kotvená dolů pak ulétla nad obrazovku) */
  #vIdle { flex-direction: column; align-items: center; justify-content: center; gap: 4vh;
           background: radial-gradient(60% 50% at 50% 42%, rgba(46,208,235,.07), transparent 70%), var(--bg); }
  #idleLogo { position: absolute; top: 4vh; right: 3vw; height: 5.5vh; opacity: .96; }
  #vIdle .brand { font-size: 7vw; }
  #idleClaim { color: var(--dim); font-size: 1.6vw; letter-spacing: .12em; text-transform: uppercase; }
  /* běží-li reklama, velký textový nápis uprostřed zmizí — scéna patří produktu:
     karta sedí NATVRDO v levém spodním rohu (absolutně — nezávisle na flexu) */
  #vIdle.adOn .brand, #vIdle.adOn #idleClaim { display: none; }
  #vIdle.adOn { gap: 0; }
  #vIdle.adOn #adCard { position: absolute; left: 3vw; bottom: 5vh; margin: 0; max-width: 48vw; }

  /* ── Apple Liquid Glass karta (v4.8.3) ─────────────────────────────────────
     Vrstvy: barevná aura (#adAura, barva z fotky produktu) → skleněná karta
     (.liquid-glass: lom světla přes SVG mapu v Chromiu, jinde matné sklo)
     → obsah. Sklo je tmavě tónované, aby text zůstal čitelný na dálku. */
  #adAura { position: absolute; inset: 0; pointer-events: none; z-index: 0; opacity: 0; transition: opacity 1.2s ease; }
  #vIdle.adOn #adAura { opacity: 1; }
  .orb { position: absolute; border-radius: 50%; will-change: transform;
         background: radial-gradient(circle at 50% 50%, var(--oc) 0%, transparent 66%);
         transition: background 1.4s ease; }
  .orb.o1 { --oc: rgba(var(--a1, 46,208,235), .55); width: 44vw; height: 44vw; left: -10vw; bottom: 12vh; animation: drift1 22s ease-in-out infinite alternate; }
  .orb.o2 { --oc: rgba(var(--a2, 10,132,255), .45); width: 38vw; height: 38vw; left: 30vw; bottom: -14vh; animation: drift2 27s ease-in-out infinite alternate; }
  .orb.o3 { --oc: rgba(var(--a1, 46,208,235), .22); width: 30vw; height: 30vw; left: 58vw; top: 6vh;  animation: drift1 31s ease-in-out infinite alternate-reverse; }
  @keyframes drift1 { from { transform: translate(0,0) scale(1); } to { transform: translate(6vw,-5vh) scale(1.12); } }
  @keyframes drift2 { from { transform: translate(0,0) scale(1.05); } to { transform: translate(-7vw,4vh) scale(.92); } }
  @media (prefers-reduced-motion: reduce) { .orb { animation: none; } }

  .liquid-glass { position: relative; border-radius: var(--lg-radius, 36px); isolation: isolate;
                  box-shadow: 0 30px 80px rgba(0,0,0,.55), 0 2px var(--lg-outer-shadow-blur, 24px) rgba(0,0,0,.25); }
  .liquid-glass::before { content: ''; position: absolute; inset: 0; z-index: 1; border-radius: inherit; pointer-events: none;
                  box-shadow: inset 0 0 var(--lg-shadow-blur, 20px) var(--lg-shadow-spread, -5px) var(--lg-shadow-color, rgba(255,255,255,.45)),
                              inset 0 1px 0 rgba(255,255,255,.28), inset 0 -1px 0 rgba(255,255,255,.06);
                  background-color: rgba(var(--lg-tint-color, 13,17,23), var(--lg-tint-opacity, .34)); }
  .liquid-glass::after { content: ''; position: absolute; inset: 0; z-index: -1; border-radius: inherit; isolation: isolate;
                  backdrop-filter: var(--lg-filter, blur(22px) saturate(1.7));
                  -webkit-backdrop-filter: var(--lg-filter, blur(22px) saturate(1.7)); }
  /* odlesk na horní hraně skla (jako na iOS 26) */
  #adSheen { position: absolute; inset: 0; z-index: 2; border-radius: inherit; pointer-events: none;
             background: linear-gradient(135deg, rgba(255,255,255,.16) 0%, rgba(255,255,255,.04) 28%, transparent 46%); }
  #adCard > * { position: relative; z-index: 3; }
  #adCard > #adSheen { position: absolute; z-index: 2; }
  #adCard { display: none; align-items: center; gap: 2.4vw; border-radius: 36px;
            padding: 3.6vh 2.6vw 3.6vh 2vw; max-width: 56vw;
            opacity: 0; transform: translateY(1.6vh) scale(.985);
            transition: opacity .7s cubic-bezier(.2,.8,.2,1), transform .8s cubic-bezier(.2,.8,.2,1); }
  #adCard.show { opacity: 1; transform: none; }
  #adImg { height: 30vh; max-width: 22vw; object-fit: contain; border-radius: 18px;
           filter: drop-shadow(0 2.2vh 2.6vh rgba(0,0,0,.5)); }
  #adTitle { font-size: 2.3vw; font-weight: 800; line-height: 1.2; }
  /* parametry: každý údaj na vlastním řádku (v4.8.2) — čitelné na dálku od pultu */
  #adSpecs { margin-top: 1.4vh; font-size: 1.55vw; line-height: 1.5; color: rgba(255,255,255,.84); font-weight: 500; }
  #adSpecs div { white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
  #adCard > div { min-width: 0; }   /* jinak dlouhý řádek roztáhne kartu místo „…“ */
  /* cena ve skleněné „pilulce" */
  #adPrice { display: inline-block; color: #fff; font-size: 3vw; font-weight: 900; margin-top: 2.2vh; letter-spacing: .01em;
             padding: .7vh 1.4vw .9vh; border-radius: 999px;
             background: linear-gradient(180deg, rgba(var(--a1, 46,208,235), .34), rgba(var(--a1, 46,208,235), .16));
             border: 1px solid rgba(255,255,255,.22);
             box-shadow: inset 0 1px 0 rgba(255,255,255,.35), 0 .8vh 2.4vh rgba(0,0,0,.25);
             text-shadow: 0 1px 2px rgba(0,0,0,.35); transition: background 1.2s ease; }

  /* ── FORMULÁŘ ── */
  /* nižší monitor (768 px) + firemní pole: karta je vyšší než obrazovka a body má
     overflow:hidden — bez vlastního posuvu by „Odeslat" zůstalo mimo dosah */
  #vForm { align-items: safe center; justify-content: center; overflow-y: auto; padding: 2vh 0; }
  .formCard { width: min(880px, 92vw); background: var(--panel); border: 1px solid var(--line);
              border-radius: 28px; padding: 44px 48px; }
  .formCard h1 { font-size: 34px; margin-bottom: 6px; }
  .formCard .sub { color: var(--dim); font-size: 17px; margin-bottom: 26px; }
  .seg { display: flex; gap: 10px; margin-bottom: 22px; }
  .seg button { flex: 1; font-size: 18px; padding: 14px; border-radius: 14px; border: 1px solid var(--line);
                background: transparent; color: var(--dim); cursor: pointer; }
  .seg button.on { background: rgba(46,208,235,.12); border-color: var(--cyan); color: var(--txt); }
  .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; }
  .grid .full { grid-column: 1 / -1; }
  label { display: block; font-size: 14px; color: var(--dim); margin: 0 0 6px 2px; }
  input, textarea { width: 100%; font-size: 20px; padding: 14px 16px; color: var(--txt);
    background: #0a0d12; border: 1px solid var(--line); border-radius: 14px; outline: none; }
  input:focus, textarea:focus { border-color: var(--blue); box-shadow: 0 0 0 3px rgba(10,132,255,.25); }
  .companyOnly { display: none; }
  .isCompany .companyOnly { display: block; }
  #fSubmit { width: 100%; margin-top: 26px; font-size: 22px; font-weight: 700; color: #fff;
    padding: 18px; border: 0; border-radius: 16px; cursor: pointer;
    background: linear-gradient(180deg, #1a73e8, #0058bd); box-shadow: 0 8px 24px rgba(10,132,255,.35); }
  /* QA 12/2026: bílý text na #52a9ff→#0a84ff měl 2,5–3,7 : 1 → sytější modrá 4,5–6,7 : 1 */
  #fSubmit:disabled { opacity: .5; }
  #fErr { color: #ff6b6b; font-size: 16px; margin-top: 14px; min-height: 20px; }

  /* ── KOŠÍK ── */
  #vCart { flex-direction: column; padding: 6vh 8vw; }
  #vCart header { display: flex; align-items: baseline; justify-content: space-between; margin-bottom: 4vh; }
  #vCart header .brand { font-size: 3vw; }
  #cartRows { flex: 1; overflow: hidden; display: flex; flex-direction: column; gap: 1.4vh; }
  .cRow { display: flex; justify-content: space-between; align-items: baseline; gap: 2vw;
          font-size: 2.2vw; border-bottom: 1px solid var(--line); padding-bottom: 1.2vh; }
  .cRow .nm { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
  .cRow .qt { color: var(--dim); font-size: 1.6vw; flex: 0 0 auto; }
  .cRow .pr { flex: 0 0 auto; font-weight: 700; font-variant-numeric: tabular-nums; }
  #cartTotalRow { display: flex; justify-content: space-between; align-items: baseline;
                  margin-top: 3vh; padding-top: 2.5vh; border-top: 2px solid rgba(46,208,235,.4); }
  #cartTotalRow .lbl { font-size: 2.4vw; color: var(--dim); text-transform: uppercase; letter-spacing: .08em; }
  #cartTotal { font-size: 5.4vw; font-weight: 900; color: var(--cyan); font-variant-numeric: tabular-nums; }

  /* ── ÚČTENKA / DĚKUJEME ── */
  #vDone { flex-direction: column; align-items: center; justify-content: center; gap: 2.5vh; text-align: center; }
  #vDone .big { font-size: 4.4vw; font-weight: 900; }
  #vDone .amount { font-size: 6.5vw; font-weight: 900; color: var(--green); font-variant-numeric: tabular-nums; }
  #vDone .sub { color: var(--dim); font-size: 2vw; }
  .check { width: 9vw; height: 9vw; border-radius: 50%; background: rgba(53,208,127,.12);
           border: 2px solid var(--green); display: flex; align-items: center; justify-content: center; }
  .check svg { width: 4.5vw; height: 4.5vw; stroke: var(--green); stroke-width: 3; fill: none; }
</style>
</head>
<body>

<section id="vIdle" class="view on">
  <img id="idleLogo" src="assets/img/applefix-logo.png" alt="AppleFix">
  <div class="brand">APPLE<span class="fx">⌁</span>FIX</div>
  <div id="idleClaim">servis se vším všudy</div>
  <div id="adAura"><div class="orb o1"></div><div class="orb o2"></div><div class="orb o3"></div></div>
  <div id="adCard">
    <div id="adSheen"></div>
    <img id="adImg" alt="">
    <div>
      <div id="adTitle"></div>
      <div id="adSpecs"></div>
      <div id="adPrice"></div>
    </div>
  </div>
</section>

<section id="vForm" class="view">
  <form class="formCard" id="clientForm" autocomplete="off">
    <h1>Vyplňte prosím své údaje</h1>
    <div class="sub">Údaje se rovnou propíší k vaší zakázce — děkujeme, šetříte nám čas ✦</div>
    <div class="seg">
      <button type="button" id="segPrivate" class="on">Soukromá osoba</button>
      <button type="button" id="segCompany">Firma</button>
    </div>
    <div class="grid" id="formGrid">
      <div class="companyOnly full"><label>Název firmy</label><input name="company_name" maxlength="160"></div>
      <div class="companyOnly"><label>IČO</label><input name="ico" maxlength="20" inputmode="numeric"></div>
      <div class="companyOnly"><label>DIČ</label><input name="dic" maxlength="20"></div>
      <div><label>Jméno *</label><input name="first_name" maxlength="80" required></div>
      <div><label>Příjmení *</label><input name="last_name" maxlength="80" required></div>
      <div><label>Telefon *</label><input name="phone" type="tel" maxlength="40" required inputmode="tel"></div>
      <div><label>E-mail</label><input name="email" type="email" maxlength="120" inputmode="email"></div>
      <div class="full"><label>Adresa</label><textarea name="address" rows="2" maxlength="300"></textarea></div>
    </div>
    <button id="fSubmit" type="submit">Odeslat</button>
    <div id="fErr"></div>
  </form>
</section>

<section id="vCart" class="view">
  <header>
    <div class="brand">APPLE<span class="fx">⌁</span>FIX</div>
    <div style="color:var(--dim);font-size:1.6vw">Pokladna</div>
  </header>
  <div id="cartRows"></div>
  <div id="cartTotalRow">
    <span class="lbl">Celkem</span>
    <span id="cartTotal">0 Kč</span>
  </div>
</section>

<section id="vDone" class="view">
  <div class="check"><svg viewBox="0 0 24 24"><path d="M4 12.5 10 18 20 6"/></svg></div>
  <div class="big" id="doneTitle">Zaplaceno — děkujeme!</div>
  <div class="amount" id="doneAmount"></div>
  <div class="sub" id="doneSub"></div>
</section>

<script>
(function () {
  var TOKEN = <?php echo json_encode($bootToken); ?>;
  var PREVIEW = <?php echo json_encode($preview); ?>;
  var API = 'api/customer_display.php';
  var stateId = 0, doneTimer = null, formLastKey = 0;

  var views = { idle: vIdle, client_form: vForm, cart: vCart, receipt: vDone };
  function show(name) {
    Object.keys(views).forEach(function (k) { views[k].classList.toggle('on', k === name); });
    if (name !== 'client_form') document.body.style.cursor = 'none';
    else document.body.style.cursor = 'auto';
  }
  function fmt(n) { return (Math.round(n * 100) / 100).toLocaleString('cs-CZ') + ' Kč'; }

  /* ── typ klienta ── */
  function setType(company) {
    clientForm.classList.toggle('isCompany', company);
    segCompany.classList.toggle('on', company);
    segPrivate.classList.toggle('on', !company);
  }
  segPrivate.onclick = function () { setType(false); };
  segCompany.onclick = function () { setType(true); };

  // „klient právě píše" — poslední úhoz v kterémkoli poli (input i textarea)
  formGrid.addEventListener('input', function () { formLastKey = Date.now(); });

  /* ── stavy z payloadu ── */
  function apply(mode, payload) {
    payload = payload || {};
    if (mode === 'client_form') {
      // Opakované poslání formuláře NEmaže, co už klient napsal — resetuje se
      // jen při čerstvém otevření (z reklamy/košíku/účtenky).
      if (!vForm.classList.contains('on')) {
        clientForm.reset(); setType(false); fErr.textContent = ''; fSubmit.disabled = false;
        formLastKey = 0;
      }
    } else if (mode === 'cart') {
      var rows = payload.items || [];
      cartRows.innerHTML = '';
      rows.slice(-12).forEach(function (it) {
        var d = document.createElement('div'); d.className = 'cRow';
        var nm = document.createElement('span'); nm.className = 'nm'; nm.textContent = it.name || '';
        var qt = document.createElement('span'); qt.className = 'qt';
        qt.textContent = (it.qty > 1 ? it.qty + ' ×' : '');
        var pr = document.createElement('span'); pr.className = 'pr'; pr.textContent = fmt(it.line_total || 0);
        d.appendChild(nm); d.appendChild(qt); d.appendChild(pr);
        cartRows.appendChild(d);
      });
      cartTotal.textContent = fmt(payload.total || 0);
    } else if (mode === 'receipt') {
      doneTitle.textContent = 'Zaplaceno — děkujeme!';
      doneAmount.textContent = fmt(payload.total || 0);
      doneSub.textContent = payload.change > 0 ? ('Vráceno: ' + fmt(payload.change)) : '';
      clearTimeout(doneTimer);
      doneTimer = setTimeout(function () { show('idle'); }, 10000);
    }
    show(mode);
  }

  /* ── odeslání formuláře klientem ── */
  clientForm.addEventListener('submit', function (e) {
    e.preventDefault();
    var data = {
      customer_type: clientForm.classList.contains('isCompany') ? 'company' : 'private',
      company_name: clientForm.company_name.value, ico: clientForm.ico.value, dic: clientForm.dic.value,
      first_name: clientForm.first_name.value, last_name: clientForm.last_name.value,
      phone: clientForm.phone.value, email: clientForm.email.value, address: clientForm.address.value
    };
    if (!data.first_name.trim() || !data.last_name.trim() || !data.phone.trim()) {
      fErr.textContent = 'Vyplňte prosím jméno, příjmení a telefon.'; return;
    }
    if (PREVIEW) { doneTitle.textContent = 'Děkujeme!'; doneAmount.textContent = ''; doneSub.textContent = 'Údaje jsme předali obsluze.'; show('receipt'); return; }
    fSubmit.disabled = true;
    fetch(API, { method: 'POST', headers: { 'Content-Type': 'application/json' },
                 body: JSON.stringify({ token: TOKEN, action: 'reply', data: data }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) { fErr.textContent = 'Odeslání se nepovedlo, zkuste to prosím znovu.'; fSubmit.disabled = false; return; }
        doneTitle.textContent = 'Děkujeme!'; doneAmount.textContent = '';
        doneSub.textContent = 'Údaje jsme předali obsluze.';
        clearTimeout(doneTimer); doneTimer = setTimeout(function () { show('idle'); }, 6000);
        show('receipt');
      })
      .catch(function () { fErr.textContent = 'Chyba spojení — zkuste to prosím znovu.'; fSubmit.disabled = false; });
  });

  /* ── reklamní kolotoč ── */
  var products = [], adIx = 0, adTimer = null;
  // náhodné pořadí (server posílá náhodnou várku, po každém kole se zamíchá znovu)
  function shuffle(a) {
    for (var i = a.length - 1; i > 0; i--) { var j = Math.floor(Math.random() * (i + 1)); var t = a[i]; a[i] = a[j]; a[j] = t; }
    return a;
  }
  // Barva aury za sklem = převládající SYTÁ barva fotky produktu (modrý iPhone → modrá
  // záře, zlatý → teplá). Šedé/bílé/černé produkty nechají firemní tyrkysovou.
  function tintFromImage(img) {
    var a1 = '46,208,235', a2 = '10,132,255';
    try {
      var c = document.createElement('canvas'), n = 48; c.width = n; c.height = n;
      var x = c.getContext('2d', { willReadFrequently: true }); x.drawImage(img, 0, 0, n, n);
      var d = x.getImageData(0, 0, n, n).data, r = 0, g = 0, b = 0, w = 0;
      for (var i = 0; i < d.length; i += 4) {
        if (d[i + 3] < 128) continue;
        var mx = Math.max(d[i], d[i+1], d[i+2]), mn = Math.min(d[i], d[i+1], d[i+2]);
        var sat = mx ? (mx - mn) / mx : 0;
        if (sat < .28 || mx < 60) continue;           // šedá, bílá, černá — nepočítat
        var k = sat * sat; r += d[i] * k; g += d[i+1] * k; b += d[i+2] * k; w += k;
      }
      if (w > 4) {
        r /= w; g /= w; b /= w;
        var m = 235 / Math.max(r, g, b, 1);          // rozjasnit na zářivou barvu
        a1 = [r, g, b].map(function (v) { return Math.min(255, Math.round(v * m)); }).join(',');
        a2 = [r * .55 + 10, g * .55 + 60, b * .55 + 120].map(function (v) { return Math.min(255, Math.round(v * m * .9)); }).join(',');
      }
    } catch (e) { /* cizí doména bez CORS → firemní barvy */ }
    var st = document.getElementById('vIdle').style;
    st.setProperty('--a1', a1); st.setProperty('--a2', a2);
  }
  // cena po česku jako na cenovce v obchodě: 20.000,-
  function fmtAd(n) { return String(Math.round(n)).replace(/\B(?=(\d{3})+(?!\d))/g, '.') + ',-'; }
  function nextAd() {
    if (!products.length) {
      adCard.style.display = 'none';
      document.getElementById('vIdle').classList.remove('adOn');
      return;
    }
    if (adIx >= products.length) { adIx = 0; shuffle(products); }
    var p = products[adIx]; adIx++;
    document.getElementById('vIdle').classList.add('adOn');
    adCard.classList.remove('show');
    setTimeout(function () {
      adImg.src = p.image; adTitle.textContent = p.title;
      adImg.onload = function () { tintFromImage(adImg); };
      adSpecs.textContent = '';
      (p.lines || []).forEach(function (l) {
        var d = document.createElement('div'); d.textContent = l; adSpecs.appendChild(d);
      });
      adPrice.textContent = fmtAd(p.price);
      adCard.style.display = 'flex';
      void adCard.offsetWidth;   // reflow místo requestAnimationFrame — ten v okně
      adCard.classList.add('show');   // na pozadí nejede a karta by zůstala neviditelná
    }, 600);
  }
  function loadProducts() {
    if (PREVIEW) {
      products = [
        { title: 'MacBook Pro 14″ M2 Max (2023)', price: 20000,
          lines: ['12 core CPU / 30 core GPU', '32 GB RAM', '512 GB SSD', 'Space Gray', 'Stav A', 'Baterie 91 %'],
          image: 'https://admin.applefix.cloud/media/products/macbook-pro-14-space-gray-model.png' },
        { title: 'iPhone 15 Pro', price: 21990,
          lines: ['128 GB', 'Natural Titanium', 'Stav A', 'Baterie 96 %'],
          image: 'https://admin.applefix.cloud/media/products/iphone_12_white-model.png' }
      ];
      adIx = 0; nextAd(); return;
    }
    fetch(API + '?token=' + encodeURIComponent(TOKEN) + '&action=products')
      .then(function (r) { return r.json(); })
      .then(function (d) { products = shuffle((d && d.products) || []); adIx = 0; nextAd(); })
      .catch(function () {});
  }
  adTimer = setInterval(nextAd, 8000);
  setInterval(loadProducts, 10 * 60 * 1000);
  loadProducts();

  /* ── polling stavu ── */
  function poll() {
    if (PREVIEW) return;
    fetch(API + '?token=' + encodeURIComponent(TOKEN) + '&action=state&after=' + stateId)
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d || !d.ok) return;
        if (d.state_id > stateId && d.mode) {
          // Neshazovat rozepsaný formulář: pokud klient v posledních 20 s
          // něco napsal, jiný režim se NEpotvrdí (stateId se neposune) —
          // další poll to zkusí znovu a stav se ukáže, jakmile klient dopíše.
          var typing = vForm.classList.contains('on') && (Date.now() - formLastKey < 20000);
          if (!(typing && d.mode !== 'client_form')) {
            stateId = d.state_id;
            apply(d.mode, d.payload);
          }
        }
      })
      .catch(function () {});
  }
  setInterval(poll, 1500);
  poll();

  if (PREVIEW && views[PREVIEW]) {
    if (PREVIEW === 'cart') apply('cart', { items: [
      { name: 'Výměna displeje iPhone 13', qty: 1, line_total: 2990 },
      { name: 'Tvrzené sklo 3D', qty: 2, line_total: 598 },
      { name: 'Kryt MagSafe průhledný', qty: 1, line_total: 449 } ], total: 4037 });
    else if (PREVIEW === 'receipt') apply('receipt', { total: 4037, change: 963 });
    else apply(PREVIEW, {});
  }
})();
</script>
<script type="module">
  // Apple Liquid Glass (fyzikální lom přes SVG displacement mapu; Safari/Firefox → matné sklo)
  import { attachLiquidGlass } from './assets/js/lg-lens.js?v=1';
  var card = document.getElementById('adCard');
  if (card) {
    attachLiquidGlass(card, {
      radius: 36, thickness: 70, bezel: 30, ior: 2.4, scaleRatio: 1.0, blur: 7,
      specularOpacity: .6, specularSaturation: 6,
      tintColor: '#0d1117', tintOpacity: 34,
      shadowColor: '#ffffff', shadowBlur: 18, shadowSpread: -6, outerShadowBlur: 30,
    });
  }
</script>
</body>
</html>
