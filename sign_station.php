<?php
/* PODPISOVÁ STANICE — celoobrazovková stránka pro iPad na pultu.
   Přihlášený zaměstnanec ji otevře (a přidá na plochu jako PWA), stanice pak
   sama zobrazuje podpisové požadavky poslané z detailu zakázky. */
require_once 'includes/config.php';
require_once 'includes/functions.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

$branchLabel = getBranchLabel((int)getCurrentStaffBranchId()) ?: get_setting('company_name', 'AppleFix');

/* Sdílená stanice (iPad na pultu): konkrétní zákazník a jeho jazyk přicházejí až
   v poll odpovědi z api/sign_station.php (pole req.lang). Server proto vykreslí
   statický „shell" v DEFAULTNÍM jazyce dokladů (bez zákazníka → 'cs') a JS přepne
   texty pro zákazníka podle jazyka konkrétní zakázky (SIGN_L10N níže).
   ?lang= umožní stanici napevno přepnout — stejně jako u ostatních dokladů. */
$target_lang = $_GET['lang'] ?? crmCustomerDocLang('cs');
if (!function_exists('_l')) { function _l($key) { global $target_lang; return __($key, $target_lang); } }

/* Slovník viditelných textů pro ZÁKAZNÍKA ve všech jazycích dokladů (uk→en → cs/en;
   ru pro paritu), aby JS přepnul podpisové plátno i potvrzení dle jazyka zakázky. */
$__sign_l10n = [];
foreach (['cs', 'en', 'ru'] as $__l) {
    $__sign_l10n[$__l] = [
        'doc_reception'   => __('sign_doc_title_reception', $__l),
        'doc_pickup'      => __('sign_doc_title_pickup', $__l),
        'doc_complaint'   => __('sign_doc_title_complaint', $__l),
        'not_now'         => __('sign_not_now', $__l),
        'sign'            => __('sign_btn', $__l),
        'signed'          => __('sign_signed', $__l),
        'saved_emailed'   => __('sign_saved_emailed', $__l),
        'saved_stored'    => __('sign_saved_stored', $__l),
        'clear'           => __('sign_clear', $__l),
        'save'            => __('sign_save', $__l),
        'signing_by'      => __('sign_signing_by', $__l),
        'sub_reception'   => __('sign_intake_short', $__l),
        'sub_pickup'      => __('sign_pickup', $__l),
        'sub_complaint'   => __('sign_complaint_short', $__l),
        'terms_reception' => __('sign_terms_reception', $__l),
        'terms_pickup'    => __('sign_terms_pickup', $__l),
        'terms_complaint' => __('sign_terms_complaint', $__l),
        'served_by'       => __('sign_served_by', $__l),
    ];
}
?>
<!DOCTYPE html>
<html lang="<?php echo e($target_lang); ?>" data-bs-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title><?php echo e(_l('sign_station_link')); ?> — AppleFix</title>
    <link rel="icon" type="image/png" href="/assets/img/favicon.png">
    <link rel="apple-touch-icon" href="/assets/img/apple-touch-icon.png">
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="theme-color" content="#0d1512">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/sf-pro.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/sf-pro.css'); ?>">
    <link rel="stylesheet" href="assets/css/crm-shell.css?v=<?php echo (int)@filemtime(__DIR__ . '/assets/css/crm-shell.css'); ?>">
    <style>
        html, body { height: 100%; background: #070a09 !important; }
        body { font-family: 'SF Pro Display', -apple-system, sans-serif; margin: 0; overflow: hidden;
               display: flex; align-items: center; justify-content: center; color: #eef2f8; }
        .station-idle { text-align: center; padding: 24px; max-width: 100%; box-sizing: border-box; overflow-wrap: anywhere; }
        .station-idle img { height: auto; max-height: 54px; max-width: 100%; filter: invert(1); opacity: .9; }
        .station-idle h1 { font-size: 26px; font-weight: 800; letter-spacing: -.02em; margin: 26px 0 6px; }
        .station-idle .sub { color: rgba(255,255,255,.45); font-size: 14px; font-weight: 300; }
        .station-idle .pulse {
            width: 10px; height: 10px; border-radius: 50%; background: #3be8a8; margin: 26px auto 0;
            animation: stationPulse 2.2s ease-in-out infinite;
        }
        @keyframes stationPulse {
            0%, 100% { box-shadow: 0 0 0 0 rgba(59,232,168,.45); }
            55%      { box-shadow: 0 0 0 16px rgba(59,232,168,0); }
        }
        .station-branch { position: fixed; bottom: 18px; left: 0; right: 0; text-align: center;
                          color: rgba(255,255,255,.55); font-size: 12px; font-weight: 300; padding: 0 16px; }
        /* QA 12/2026: patička .3 měla 2,6 : 1 → .55 (≈ 6 : 1), stanice zůstává tmavá */
    </style>
</head>
<body>

<div class="station-idle">
    <img src="assets/img/logo-black.png" alt="AppleFix">
    <h1><?php echo e(_l('sign_station_link')); ?></h1>
    <div class="sub"><?php echo e(_l('sign_station_idle')); ?></div>
    <div class="pulse"></div>
</div>
<div class="station-branch"><?php echo e($branchLabel); ?> · <?php echo e(_l('sign_logged_in_as')); ?>: <?php echo e($_SESSION['full_name'] ?? $_SESSION['username'] ?? ''); ?><span id="wakeState"></span></div>


<!-- Výběr z fronty (víc čekajících podpisů = klient si vybere SVOU zakázku) -->
<div id="queueChooser" style="display:none; position:fixed; inset:0; z-index:3050; background:#070a09; flex-direction:column; align-items:center; justify-content:center; padding:24px;">
    <div style="color:#eef2f8; font-size:22px; font-weight:800; margin-bottom:6px;"><?php echo e(_l('sign_chooser_title')); ?></div>
    <div style="color:rgba(255,255,255,.45); font-size:13px; font-weight:300; margin-bottom:22px;"><?php echo e(_l('sign_chooser_hint')); ?></div>
    <div id="queueList" style="display:flex; flex-direction:column; gap:12px; width:min(560px,92vw);"></div>
</div>

<!-- Náhled zakázkového listu k podpisu -->
<div id="docView" style="display:none; position:fixed; inset:0; z-index:3100; background:#eceff3; flex-direction:column;">
    <div style="flex:0 0 auto; display:flex; align-items:center; justify-content:space-between; gap:12px; padding:12px 18px; background:#0d1512; color:#eef2f8;">
        <div>
            <div style="font-size:15px; font-weight:800;" id="docViewTitle"><?php echo e(_l('order_sheet')); ?></div>
            <div style="font-size:12px; font-weight:300; color:rgba(255,255,255,.55);" id="docViewSub"></div>
        </div>
        <div style="display:flex; gap:10px;">
            <button type="button" class="btn btn-outline-light" id="docViewCancelBtn" onclick="stationDocCancel()"><?php echo e(_l('sign_not_now')); ?></button>
            <button type="button" class="btn btn-success btn-lg px-4" onclick="stationDocSign()"><i class="fas fa-pen-nib me-2"></i><span id="docViewSignLbl"><?php echo e(_l('sign_btn')); ?></span></button>
        </div>
    </div>
    <iframe id="docViewFrame" style="flex:1 1 auto; width:100%; border:0; background:#eceff3;"></iframe>
</div>

<!-- Potvrzení po podpisu -->
<div id="doneFlash" style="display:none; position:fixed; inset:0; z-index:3300; background:rgba(6,10,9,.9); backdrop-filter:blur(6px); align-items:center; justify-content:center;">
    <div style="text-align:center; color:#eef2f8;">
        <div style="width:84px; height:84px; margin:0 auto 20px; border-radius:50%; background:rgba(59,232,168,.16); border:2px solid #3be8a8; display:flex; align-items:center; justify-content:center;">
            <i class="fas fa-check" style="font-size:36px; color:#3be8a8;"></i>
        </div>
        <div id="doneFlashTitle" style="font-size:24px; font-weight:800;"><?php echo e(_l('sign_signed')); ?></div>
        <div id="doneFlashSub" style="font-size:14px; font-weight:300; color:rgba(255,255,255,.55); margin-top:6px;"></div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="assets/js/main.js?v=<?php echo (int)@filemtime(__DIR__ . '/assets/js/main.js'); ?>"></script>
<script>
// Texty pro zákazníka ve všech jazycích dokladů; JS vybere dle jazyka konkrétní zakázky (req.lang).
var SIGN_L10N = <?php echo json_encode($__sign_l10n, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;
var SIGN_DEFAULT_LANG = <?php echo json_encode($target_lang, JSON_UNESCAPED_UNICODE); ?>;
function afxSignL(lang) { return SIGN_L10N[lang] || SIGN_L10N[SIGN_DEFAULT_LANG] || SIGN_L10N.cs; }
// výchozí popisky podpisového plátna — přepíšou se dle jazyka zakázky ve stationDocSign()
window.AFX_SIGN_L10N = (function (t) { return { clear: t.clear, cancel: t.not_now, save: t.save }; })(afxSignL(SIGN_DEFAULT_LANG));
(function () {
    var busy = false;
    var current = null;
    var shownIds = [];        // id požadavků, které stanice právě ukazuje (doklad nebo výběr z fronty)
    var shownFrom = 0;        // kdy se objevily (kvůli odpovědím rozeslaným ještě před zobrazením)
    var padHandle = null;     // otevřené podpisové plátno — do rozepsaného podpisu se nesahá
    var lastTouch = 0;        // poslední dotek na stanici (i uvnitř náhledu dokladu)
    var CSRF = '<?php echo e($_SESSION['csrf_token'] ?? ''); ?>';
    var docView = document.getElementById('docView');
    var doneFlash = document.getElementById('doneFlash');

    var chooser = document.getElementById('queueChooser');

    /* Zákazník odejde od pultu a nikdo neklepne na „Teď ne": stanice by na jeho
       dokladu visela napořád a další zákazník by se nedočkal. Po téhle době bez
       JEDINÉHO doteku se sama vrátí do klidu. 4 minuty jsou víc, než kolik zabere
       přečtení a podepsání zakázkového listu, a každý dotek (i posun dokladu
       uvnitř rámu) je počítá znovu od nuly. */
    var IDLE_TIMEOUT_MS = 4 * 60 * 1000;
    var VERIFY_GRACE_MS = 6000;

    function poll() {
        fetch('api/sign_station.php', { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (!d || !d.ok) return;
                var reqs = d.requests || (d.request ? [d.request] : []);
                if (busy) { verifyShown(reqs); return; }
                if (!reqs.length) return;
                busy = true;
                touched();
                beep();                       // ať si toho obsluha i zákazník všimnou
                if (reqs.length === 1) {
                    current = reqs[0];
                    showDocument(reqs[0]);
                } else {
                    showChooser(reqs);   // víc čekajících → klient si vybere SVOU zakázku
                }
            })
            .catch(function () {});
    }

    /* Zobrazený požadavek nemusí pořád platit — obsluha ho mezitím zrušila,
       poslala místo něj nový, nebo mu vypršela platnost. Bez téhle kontroly
       stanice zůstane viset na mrtvém požadavku a nikomu dalšímu se neozve. */
    function verifyShown(reqs) {
        if (!shownIds.length || (Date.now() - shownFrom) < VERIFY_GRACE_MS) return;
        var ids = reqs.map(function (r) { return r.id; });
        if (current) {
            if (ids.indexOf(current.id) !== -1) return;
            if (padHandle) return;    // klient právě podepisuje — plátno mu pod rukou nezavřeme
            stationIdle();
            return;
        }
        // výběr z fronty se drží živý: vyřízené položky zmizí, nové přibudou
        if (!reqs.length) { stationIdle(); return; }
        if (ids.join(',') !== shownIds.join(',')) {
            // Seznam se právě přestavěl — na okamžik zablokovat klikání, ať prst
            // mířící na svoji zakázku netrefí kartu, která se pod ním posunula
            // (klient by otevřel doklad cizího zákazníka).
            showChooser(reqs);
            var list = document.getElementById('queueList');
            if (list) {
                list.style.pointerEvents = 'none';
                setTimeout(function () { list.style.pointerEvents = ''; }, 800);
            }
        }
    }

    function stationIdle() {
        if (padHandle) { try { padHandle.close(); } catch (e) {} padHandle = null; }
        hideDocument();
        current = null;
        shownIds = [];
        shownFrom = 0;
        busy = false;
    }

    function cancelRequest(id) {
        var fd = new FormData();
        fd.append('action', 'cancel');
        fd.append('request_id', id);
        fd.append('csrf_token', CSRF);
        return fetch('api/request_signature.php', { method: 'POST', body: fd, credentials: 'same-origin' });
    }

    // Výběr z fronty: karta = jméno klienta (velké) + zařízení + kdo poslal
    function showChooser(reqs) {
        var list = document.getElementById('queueList');
        list.innerHTML = '';
        reqs.forEach(function (r) {
            var b = document.createElement('button');
            b.type = 'button';
            b.style.cssText = 'display:block;width:100%;text-align:left;background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.14);border-radius:16px;padding:16px 18px;color:#eef2f8;';
            b.innerHTML = '<div style="font-size:19px;font-weight:800;">' + esc(r.customer) + '</div>' +
                '<div style="font-size:13px;font-weight:300;color:rgba(255,255,255,.55);margin-top:3px;">' +
                esc(r.order_code) + ' · ' + esc(r.device) + (r.amount ? ' · ' + esc(r.amount) : '') +
                (r.requested_by ? ' · ' + esc(afxSignL(SIGN_DEFAULT_LANG).served_by) + ' ' + esc(r.requested_by) : '') + '</div>';
            b.addEventListener('click', function () {
                chooser.style.display = 'none';
                current = r;
                showDocument(r);
            });
            list.appendChild(b);
        });
        current = null;
        shownIds = reqs.map(function (r) { return r.id; });
        shownFrom = Date.now();
        chooser.style.display = 'flex';
    }
    function esc(t) { var d = document.createElement('div'); d.textContent = String(t == null ? '' : t); return d.innerHTML; }

    // 1) Klientovi se ukáže CELÝ zakázkový list (v jeho jazyce, bez ovládání)
    function showDocument(req) {
        var t = afxSignL(req.lang);
        try { document.documentElement.lang = req.lang || SIGN_DEFAULT_LANG; } catch (e) {}
        document.getElementById('docViewTitle').textContent =
            req.document_id ? (req.station_title || 'Dokument')
                : (req.complaint_id ? t.doc_complaint : (req.sig_type === 'vydej' ? t.doc_pickup : t.doc_reception));
        var cBtn = document.getElementById('docViewCancelBtn'); if (cBtn) cBtn.textContent = t.not_now;
        var sLbl = document.getElementById('docViewSignLbl'); if (sLbl) sLbl.textContent = t.sign;
        document.getElementById('docViewSub').textContent =
            req.order_code + ' · ' + req.customer + ' · ' + req.device + (req.amount ? ' · ' + req.amount : '');
        var frame = document.getElementById('docViewFrame');
        // Doklad je ve vlastním rámu — dotek uvnitř (posun, čtení) se do stanice
        // jinak nedostane a auto-timeout by naskočil zákazníkovi pod rukama.
        frame.onload = function () {
            try {
                var fd = frame.contentDocument;
                if (!fd) return;
                ['pointerdown', 'touchstart', 'touchmove', 'scroll'].forEach(function (ev) {
                    fd.addEventListener(ev, touched, { capture: true, passive: true });
                });
            } catch (e) {}
        };
        frame.src = req.document_id
            ? 'print_document.php?id=' + encodeURIComponent(req.document_id)
            : (req.complaint_id
                ? 'print_complaint.php?id=' + encodeURIComponent(req.complaint_id)
                : 'print_order.php?id=' + encodeURIComponent(req.order_id) + '&plain=1');
        shownIds = [req.id];
        shownFrom = Date.now();
        touched();
        docView.style.display = 'flex';
    }
    function hideDocument() {
        docView.style.display = 'none';
        chooser.style.display = 'none';
        document.getElementById('docViewFrame').src = 'about:blank';
    }

    window.stationDocCancel = function () {
        if (!current) return;
        cancelRequest(current.id).finally(function () { stationIdle(); });
    };

    // 2) Podpisové plátno; zrušení vrací na dokument (požadavek žije dál)
    window.stationDocSign = function () {
        if (!current) return;
        var req = current;
        var t = afxSignL(req.lang);
        // popisky podpisového plátna v jazyce zakázky (Smazat / Teď ne / Uložit podpis)
        window.AFX_SIGN_L10N = { clear: t.clear, cancel: t.not_now, save: t.save };
        padHandle = afxSignaturePad({
            title: t.signing_by + ' ' + req.customer,
            subtitle: (req.document_id ? (req.station_sub || req.station_title || '') : (req.complaint_id ? t.sub_complaint : (req.sig_type === 'vydej' ? t.sub_pickup : t.sub_reception))) + ' · ' + req.order_code + ' · ' + req.device + (req.amount ? ' · ' + req.amount : ''),
            // ⚖️ Souhlasná/právní věta: rozhodná je ČESKÁ verze, cizí jazyk je jen zdvořilostní překlad.
            terms: req.document_id ? (req.station_terms || '') : (req.complaint_id ? t.terms_complaint : (req.sig_type === 'vydej' ? t.terms_pickup : t.terms_reception)),
            onSave: function (dataUrl) {
                padHandle = null;
                var fd = new FormData();
                if (req.document_id) { fd.append('document_id', req.document_id); }
                else if (req.complaint_id) { fd.append('complaint_id', req.complaint_id); }
                else { fd.append('order_id', req.order_id); }
                fd.append('sig_type', req.sig_type);
                fd.append('image', dataUrl);
                fd.append('request_id', req.id);
                fd.append('csrf_token', CSRF);
                fetch('api/save_signature.php', { method: 'POST', body: fd })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        // v4.2.0: uložení selhalo (odhlášená relace, plný disk…) → dřív stanice
                        // přesto ukázala „Podepsáno“ a podpis nikde nebyl. Dokument zůstává
                        // na obrazovce, klient podepíše znovu.
                        if (!j || !j.ok) {
                            alert((j && j.error) ? j.error : 'Podpis se nepodařilo uložit — zkuste to prosím znovu.');
                            if (j && /Nepřihlášeno|token/i.test(j.error || '')) { location.reload(); }
                            return;
                        }
                        hideDocument();
                        // podepsáno → hlídač platnosti už nemá co kontrolovat, ale stanice
                        // zůstává „obsazená", dokud nedoběhne potvrzení (jinak by pod ním
                        // naskočil další požadavek)
                        current = null;
                        shownIds = [];
                        // 3) potvrzení: dokument uložen k zakázce (+ e-mail, pokud odešel)
                        var ft = document.getElementById('doneFlashTitle'); if (ft) ft.textContent = t.signed;
                        document.getElementById('doneFlashSub').textContent = (j && j.emailed)
                            ? t.saved_emailed
                            : t.saved_stored;
                        doneFlash.style.display = 'flex';
                        setTimeout(function () { doneFlash.style.display = 'none'; stationIdle(); }, 3500);
                    })
                    .catch(function () { alert('Chyba spojení — podpis se neuložil, zkuste to prosím znovu.'); });
            },
            onCancel: function () { padHandle = null; /* zpět na dokument, požadavek trvá */ }
        });
    };

    /* ── DISPLEJ VZHŮRU ──────────────────────────────────────────────────────
       iPad na pultu nesmí usnout, jinak si zákazník nemá kam podepsat.
       1) Screen Wake Lock API (Safari od iOS 16.4) — drží displej, dokud je
          stránka vidět. Po zhasnutí/přepnutí aplikace se zámek ztrácí, proto se
          znovu bere při návratu na stránku.
       2) Starší iOS (před 16.4) to neumí — stanice v takovém případě jen napíše,
          že je potřeba vypnout automatické zamykání v Nastavení iPadu.
       POZOR: web NEUMÍ probudit zamčený iPad — to zvládne jen upozornění z
       aplikace na ploše. Proto je v Nastavení iPadu potřeba vypnout automatické
       zamykání (Displej a jas → Automatické zamykání → Nikdy). */
    var wakeLock = null;
    var $wakeState = document.getElementById('wakeState');
    function wakeNote(txt) { if ($wakeState) { $wakeState.textContent = txt ? ' · ' + txt : ''; } }

    function keepAwake() {
        if (!('wakeLock' in navigator)) { return noWakeSupport(); }
        navigator.wakeLock.request('screen').then(function (l) {
            wakeLock = l;
            wakeNote('displej se neuspí');
            l.addEventListener('release', function () { wakeLock = null; });
        }).catch(function () { noWakeSupport(); });
    }
    function noWakeSupport() {
        // Starší iOS (před 16.4) tohle neumí — nemá cenu předstírat, že drží
        // displej vzhůru. Řekneme rovnou, co s tím: vypnout automatické zamykání.
        wakeNote('displej se může uspat → Nastavení → Displej a jas → Automatické zamykání: Nikdy');
    }
    keepAwake();
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'visible' && wakeLock === null) { keepAwake(); }
    });

    /* ── ZVUKOVÉ UPOZORNĚNÍ NA NOVOU ŽÁDOST ──────────────────────────────────
       iOS pustí zvuk až po prvním doteku na stránce, proto se „odemkne" tichým
       tónem při prvním dotyku a od té chvíle pípne u každé nové žádosti. */
    var audioCtx = null;
    function unlockAudio() {
        if (audioCtx) { return; }
        try {
            var C = window.AudioContext || window.webkitAudioContext;
            if (!C) { return; }
            audioCtx = new C();
            var o = audioCtx.createOscillator(), g = audioCtx.createGain();
            g.gain.value = 0;                     // tichý tón jen kvůli povolení zvuku
            o.connect(g); g.connect(audioCtx.destination);
            o.start(); o.stop(audioCtx.currentTime + 0.01);
        } catch (e) { audioCtx = null; }
    }
    ['touchstart', 'mousedown', 'keydown'].forEach(function (ev) {
        document.addEventListener(ev, unlockAudio, { once: true, passive: true });
    });
    function beep() {
        if (!audioCtx) { return; }
        try {
            if (audioCtx.state === 'suspended') { audioCtx.resume(); }
            [880, 1320].forEach(function (hz, i) {          // dvojtón, ať to nezanikne v provozu
                var o = audioCtx.createOscillator(), g = audioCtx.createGain();
                o.frequency.value = hz;
                g.gain.setValueAtTime(0.0001, audioCtx.currentTime);
                g.gain.exponentialRampToValueAtTime(0.25, audioCtx.currentTime + 0.02 + i * 0.18);
                g.gain.exponentialRampToValueAtTime(0.0001, audioCtx.currentTime + 0.16 + i * 0.18);
                o.connect(g); g.connect(audioCtx.destination);
                o.start(audioCtx.currentTime + i * 0.18);
                o.stop(audioCtx.currentTime + 0.2 + i * 0.18);
            });
        } catch (e) {}
    }

    /* ── AUTO-TIMEOUT U PULTU ────────────────────────────────────────────────
       Zákazník odešel, doklad zůstal na displeji. Po IDLE_TIMEOUT_MS bez doteku
       se stanice uvolní a požadavek ZRUŠÍ — zrušit ho musí, jinak by ho poll za
       tři vteřiny ukázal znovu a stanice by se točila dokola. Pro pult je to
       stejné jako klepnutí na „Teď ne", takže obsluha přestane čekat a může
       podpis poslat znovu. Výběr z fronty se netimeoutuje: ten nic neblokuje,
       protože ukazuje všechny čekající zakázky. */
    function touched() { lastTouch = Date.now(); }
    ['pointerdown', 'touchstart', 'mousedown', 'keydown'].forEach(function (ev) {
        document.addEventListener(ev, touched, { capture: true, passive: true });
    });
    setInterval(function () {
        if (!busy || !current || !lastTouch) return;
        if ((Date.now() - lastTouch) < IDLE_TIMEOUT_MS) return;
        var id = current.id;
        stationIdle();
        cancelRequest(id);
    }, 10000);

    setInterval(poll, 3000);
    poll();
})();
</script>
</body>
</html>
