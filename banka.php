<?php
/**
 * BANKA — napojený účet KB v CRM (styl Money S3):
 * zůstatek, stažené pohyby, automatické párování příchozích plateb s fakturami
 * podle VS (+ ruční párování), synchronizace přes KB ADAA API.
 * Přístup: vedení (admin, Boss) — stejná hranice jako Účetnictví.
 */
require_once 'includes/config.php';
require_once 'includes/functions.php';
require_once 'includes/kb_api.php';
require_once 'includes/bank_gpc.php';

if ((empty($_SESSION['user_id']) && empty($_SESSION['tech_id']))
    || !(crmCanManageInvoices() || (function_exists('crmCanAccountingRead') && crmCanAccountingRead()))) {
    header('Location: index.php');
    exit;
}

require_once 'includes/header.php';
ensureBankTables();
afxEnsureInvoicePayments();

$configured = kbApiConfigured();
$lastSync = (string)get_setting('kb_last_sync_at', '');
$env = kbApiEnv();
// zdroj pohybů: nahrané výpisy GPC (dokud není ostré KB API), nebo KB API
[$bankEnv, $bankAcc] = afxBankScope();
$gpcMode = $bankAcc === AFX_GPC_ACCOUNT;
$canImport = crmCanManageInvoices() || (function_exists('crmCanAccountingEdit') && crmCanAccountingEdit());

// zůstatek — jen z lokálních dat (nevolat API při každém zobrazení stránky)
// Směr pohybu je od v4.6.0 v parametru „smer" — „dir" si vzalo řazení sloupců (asc/desc).
// Staré odkazy s ?dir=in|out dál fungují.
$fDir = trim((string)($_GET['smer'] ?? ''));
if ($fDir === '' && in_array((string)($_GET['dir'] ?? ''), ['in', 'out'], true)) { $fDir = (string)$_GET['dir']; }
$fMatch = trim((string)($_GET['match'] ?? ''));
$fFrom = trim((string)($_GET['from'] ?? ''));
$fTo = trim((string)($_GET['to'] ?? ''));
$page = max(1, (int)($_GET['p'] ?? 1));
$per = 60;

// vždy jen AKTUÁLNÍ prostředí a účet — sandbox/starý účet se nesmí míchat do čísel
$where = ['env = ?', 'account_id = ?'];
$params = [$bankEnv, $bankAcc];
if (in_array($fDir, ['in', 'out'], true)) { $where[] = 'direction = ?'; $params[] = $fDir; }
if ($fMatch === 'matched') { $where[] = "match_status IN ('auto','manual')"; }
elseif ($fMatch === 'review') { $where[] = "match_status = 'review'"; }
elseif ($fMatch === 'none') { $where[] = "match_status = 'none'"; }
elseif ($fMatch === 'ignored') { $where[] = "match_status = 'ignored'"; }
if ($fFrom !== '') { $where[] = 'booking_date >= ?'; $params[] = $fFrom; }
if ($fTo !== '') { $where[] = 'booking_date <= ?'; $params[] = $fTo; }
$wsql = 'WHERE ' . implode(' AND ', $where);

// řazení klikem na záhlaví (v4.6.0) — bílý seznam sloupců; částka se řadí se znaménkem (příchozí +, odchozí −), jak je zobrazená
$sort = crmListSort([
    'date'         => 't.booking_date, t.id',
    'counterparty' => 't.counterparty_name',
    'message'      => 't.message',
    'vs'           => 't.vs',
    'amount'       => "CASE WHEN t.direction = 'in' THEN t.amount ELSE -t.amount END",
    'match'        => 't.match_status, i.invoice_number',
], 't.booking_date DESC, t.id DESC');

$total = 0; $rows = []; $sums = ['in' => 0.0, 'out' => 0.0, 'review' => 0];
try {
    $c = $pdo->prepare("SELECT COUNT(*) FROM bank_transactions $wsql");
    $c->execute($params);
    $total = (int)$c->fetchColumn();
    $q = $pdo->prepare("SELECT t.*, i.invoice_number FROM bank_transactions t
        LEFT JOIN invoices i ON t.matched_invoice_id = i.id
        $wsql ORDER BY {$sort['sql']} LIMIT $per OFFSET " . (($page - 1) * $per));
    $q->execute($params);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    $sq = $pdo->prepare("SELECT direction, SUM(amount) s FROM bank_transactions
        WHERE env = ? AND account_id = ? AND booking_date >= DATE_FORMAT(CURDATE(), '%Y-%m-01') GROUP BY direction");
    $sq->execute([$bankEnv, $bankAcc]);
    foreach ($sq->fetchAll() as $r) {
        $sums[(string)$r['direction']] = (float)$r['s'];
    }
    $rq = $pdo->prepare("SELECT COUNT(*) FROM bank_transactions WHERE env = ? AND account_id = ? AND match_status = 'review'");
    $rq->execute([$bankEnv, $bankAcc]);
    $sums['review'] = (int)$rq->fetchColumn();
} catch (Throwable $e) {}
$pages = max(1, (int)ceil($total / $per));

// nezaplacené faktury pro ruční párování — plus ty, které párovač u některé platby
// navrhuje (jinak by se navržená faktura mimo 300 nejnovějších v nabídce tiše ztratila)
$openInvoices = [];
try {
    $openInvoices = $pdo->query("SELECT id, invoice_number, total_amount, paid_amount, status FROM invoices
        WHERE invoice_type = 'invoice' AND (
            status IN ('issued','overdue')
            OR id IN (SELECT matched_invoice_id FROM bank_transactions
                       WHERE match_status = 'review' AND matched_invoice_id IS NOT NULL)
        ) ORDER BY id DESC LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {}
?>

<div class="d-flex justify-content-between align-items-center mb-3 flex-wrap gap-2">
    <h2 class="mb-0"><i class="fas fa-file-invoice-dollar me-2"></i> <?php echo __('accounting'); ?> <span class="fs-6 text-white-50">Komerční banka<?php echo $env === 'sandbox' ? ' · SANDBOX' : ''; ?></span></h2>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <a href="navody.php?tab=banka" class="btn btn-sm btn-outline-info" title="Návod: jak funguje párování plateb a co dělat, když platba nesedí"><i class="fas fa-circle-question me-1"></i>Jak fungují platby</a>
        <?php if ($gpcMode): $__gl = (string)get_setting('bank_gpc_last_import_at', ''); ?>
        <span class="text-white-50 small">Poslední výpis: <?php echo $__gl !== '' ? date('d.m.Y H:i', strtotime($__gl)) : 'nikdy'; ?></span>
        <?php else: ?>
        <span class="text-white-50 small">Poslední sync: <?php echo $lastSync !== '' ? date('d.m.Y H:i', strtotime($lastSync)) : 'nikdy'; ?></span>
        <button class="btn btn-info" id="kbSyncBtn" <?php echo $configured ? '' : 'disabled'; ?>><i class="fas fa-rotate me-2"></i>Synchronizovat</button>
        <?php endif; ?>
        <?php if ($canImport): ?>
        <label class="btn btn-success mb-0" title="Výpis stažený z internetového bankovnictví KB ve formátu GPC/ABO — pohyby se uloží a spárují s fakturami podle VS">
            <i class="fas fa-file-import me-2"></i>Nahrát výpis (GPC)
            <input type="file" id="gpcFile" accept=".gpc,.abo,.txt,text/plain" hidden>
        </label>
        <?php endif; ?>
    </div>
</div>

<?php require 'includes/accounting_tabs.php'; ?>

<?php if ($gpcMode): ?>
<div class="alert alert-info small mb-3"><i class="fas fa-file-import me-2"></i>Pohyby se berou z <b>nahraných výpisů (GPC)</b>. Stáhni výpis v internetovém bankovnictví KB ve formátu <b>GPC (ABO)</b> a nahraj ho tlačítkem vpravo nahoře — příchozí platby se samy spárují s fakturami a e-shop objednávkami podle VS. Opakované nahrání téhož výpisu nic nezdvojí.</div>
<?php elseif (!$configured): ?>
<div class="alert alert-warning small mb-3"><i class="fas fa-lightbulb me-2"></i>Než bude KB napojená přes API, můžeš pohyby nahrávat ze staženého výpisu: tlačítko <b>Nahrát výpis (GPC)</b> vpravo nahoře.</div>
<?php endif; ?>
<?php if (!$configured && !$gpcMode): ?>
<div class="glass-panel p-4 border-secondary mb-4">
    <h5><i class="fas fa-plug me-2 text-warning"></i>Banka ještě není připojená</h5>
    <p class="text-white-50 mb-2">Napojení na Komerční banku (KB API — přímý přístup k účtu) se nastavuje jednorázově:</p>
    <ol class="text-white-50 small mb-3">
        <li>Registrace na <a href="https://developers.kb.cz" target="_blank" class="text-info">developers.kb.cz</a> → API klíče pro <b>OAuth2</b> a <b>ADAA</b> (sandbox hned, zdarma).</li>
        <li>Pro produkci: <b>kvalifikovaný certifikát I.CA/PostSignum</b> → software statement → registrace aplikace (client_id + secret).</li>
        <li>Jednatel jednou potvrdí přístup <b>KB Klíčem</b> — souhlas platí 12 měsíců.</li>
        <li>Vše se vloží do <a href="settings.php?tab=banka" class="text-info">Nastavení → Banka</a>.</li>
    </ol>
    <a href="settings.php?tab=banka" class="btn btn-outline-info"><i class="fas fa-gear me-2"></i>Otevřít nastavení banky</a>
</div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-md-3 col-6">
        <div class="glass-panel p-3 border-secondary">
            <div class="small text-white-50"><i class="fas fa-arrow-down me-1 text-success"></i>Příjmy tento měsíc</div>
            <div class="fs-5 fw-bold text-success"><?php echo formatMoney($sums['in']); ?></div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="glass-panel p-3 border-secondary">
            <div class="small text-white-50"><i class="fas fa-arrow-up me-1 text-danger"></i>Výdaje tento měsíc</div>
            <div class="fs-5 fw-bold"><?php echo formatMoney($sums['out']); ?></div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="glass-panel p-3 border-secondary">
            <div class="small text-white-50"><i class="fas fa-triangle-exclamation me-1 text-warning"></i>K prověření</div>
            <div class="fs-5 fw-bold <?php echo $sums['review'] > 0 ? 'text-warning' : ''; ?>"><?php echo $sums['review']; ?></div>
        </div>
    </div>
    <div class="col-md-3 col-6">
        <div class="glass-panel p-3 border-secondary">
            <div class="small text-white-50"><i class="fas fa-list me-1"></i>Pohybů celkem</div>
            <div class="fs-5 fw-bold"><?php echo number_format($total, 0, ',', ' '); ?></div>
        </div>
    </div>
</div>

<form method="GET" class="glass-panel p-3 border-secondary mb-3">
    <div class="row g-2 align-items-end">
        <div class="col-md-2 col-6">
            <label class="form-label small mb-1">Směr</label>
            <select name="smer" class="form-select form-select-sm">
                <option value="">— vše —</option>
                <option value="in" <?php echo $fDir === 'in' ? 'selected' : ''; ?>>Příchozí</option>
                <option value="out" <?php echo $fDir === 'out' ? 'selected' : ''; ?>>Odchozí</option>
            </select>
        </div>
        <div class="col-md-3 col-6">
            <label class="form-label small mb-1">Párování</label>
            <select name="match" class="form-select form-select-sm">
                <option value="">— vše —</option>
                <option value="matched" <?php echo $fMatch === 'matched' ? 'selected' : ''; ?>>Spárované</option>
                <option value="review" <?php echo $fMatch === 'review' ? 'selected' : ''; ?>>K prověření</option>
                <option value="none" <?php echo $fMatch === 'none' ? 'selected' : ''; ?>>Nespárované</option>
                <option value="ignored" <?php echo $fMatch === 'ignored' ? 'selected' : ''; ?>>Vyřazené z párování</option>
            </select>
        </div>
        <div class="col-md-2 col-6">
            <label class="form-label small mb-1">Od</label>
            <input type="date" name="from" value="<?php echo htmlspecialchars($fFrom); ?>" class="form-control form-control-sm">
        </div>
        <div class="col-md-2 col-6">
            <label class="form-label small mb-1">Do</label>
            <input type="date" name="to" value="<?php echo htmlspecialchars($fTo); ?>" class="form-control form-control-sm">
        </div>
        <div class="col-md-3 col-12 d-flex flex-wrap gap-2">
            <button class="btn btn-sm btn-primary flex-grow-1"><i class="fas fa-filter me-1"></i>Filtrovat</button>
            <a href="banka.php" class="btn btn-sm btn-outline-secondary">Zrušit</a>
        </div>
    </div>
</form>

<div class="table-responsive glass-panel border-secondary">
    <table class="table table-dark table-hover align-middle mb-0"<?php echo crmSortTableAttrs($sort); ?>>
        <thead>
            <tr>
                <?php echo crmSortTh('date', 'Datum', 'style="white-space:nowrap;"'); ?>
                <?php echo crmSortTh('counterparty', 'Protistrana'); ?>
                <?php echo crmSortTh('message', 'Zpráva'); ?>
                <?php echo crmSortTh('vs', 'VS'); ?>
                <?php echo crmSortTh('amount', 'Částka', 'class="text-end"'); ?>
                <?php echo crmSortTh('match', 'Párování'); ?>
                <th class="text-end">Akce</th>
            </tr>
        </thead>
        <tbody>
        <?php if (empty($rows)): ?>
            <tr><td colspan="7" class="text-center text-white-50 py-4"><?php echo $configured ? 'Zatím žádné pohyby — klikni na Synchronizovat.' : 'Nejdřív připoj banku v Nastavení.'; ?></td></tr>
        <?php else: foreach ($rows as $t):
            $in = (string)$t['direction'] === 'in';
        ?>
            <tr<?php echo (string)$t['match_status'] === 'review' ? ' style="background:rgba(255,193,7,.07);box-shadow:inset 3px 0 0 #ffc107;"' : ''; ?>>
                <td class="small" style="white-space:nowrap;"><?php echo $t['booking_date'] ? date('d.m.Y', strtotime((string)$t['booking_date'])) : '—'; ?></td>
                <td>
                    <div class="fw-semibold small"><?php echo htmlspecialchars($t['counterparty_name'] ?: '—'); ?></div>
                    <div class="small text-white-50"><?php echo htmlspecialchars((string)($t['counterparty_account'] ?? '')); ?></div>
                </td>
                <td class="small"><?php echo htmlspecialchars(mb_substr((string)($t['message'] ?? ''), 0, 60)); ?></td>
                <td><code><?php echo htmlspecialchars($t['vs'] ?: '—'); ?></code></td>
                <td class="text-end fw-bold <?php echo $in ? 'text-success' : ''; ?>"><?php echo ($in ? '+' : '−') . formatMoney((float)$t['amount']); ?></td>
                <td>
                    <?php if (in_array((string)$t['match_status'], ['auto', 'manual'], true) && !empty($t['invoice_number'])): ?>
                        <span class="badge bg-success">Faktura <?php echo htmlspecialchars($t['invoice_number']); ?></span>
                        <span class="small text-white-50"><?php echo $t['match_status'] === 'auto' ? 'auto' : 'ručně'; ?></span>
                    <?php elseif ((string)$t['match_status'] === 'review'): ?>
                        <span class="badge bg-warning text-dark">K prověření<?php echo !empty($t['invoice_number']) ? ' · ' . htmlspecialchars($t['invoice_number']) : ''; ?></span>
                        <?php if (!empty($t['match_note'])): ?>
                            <div class="small text-warning-emphasis" style="max-width:280px;"><?php echo htmlspecialchars((string)$t['match_note']); ?></div>
                        <?php endif; ?>
                    <?php elseif ((string)$t['match_status'] === 'ignored'): ?>
                        <span class="badge bg-secondary">Vyřazeno z párování</span>
                        <?php if (!empty($t['match_note'])): ?>
                            <div class="small text-white-50" style="max-width:280px;"><?php echo htmlspecialchars((string)$t['match_note']); ?></div>
                        <?php endif; ?>
                    <?php elseif ($in): ?>
                        <span class="text-white-50 small">—</span>
                    <?php endif; ?>
                </td>
                <td class="text-end" style="white-space:nowrap;">
                    <?php if ($in && !(int)($t['is_reversal'] ?? 0) && in_array((string)$t['match_status'], ['none', 'review', 'ignored'], true)): ?>
                        <button type="button" class="btn btn-sm btn-white border text-success kb-match-btn" data-id="<?php echo (int)$t['id']; ?>" data-amount="<?php echo (float)$t['amount']; ?>" data-suggest="<?php echo (int)($t['matched_invoice_id'] ?? 0); ?>" title="Spárovat s fakturou"><i class="fas fa-link"></i></button>
                    <?php endif; ?>
                    <?php if ((string)$t['match_status'] === 'ignored'): ?>
                        <button type="button" class="btn btn-sm btn-white border text-info kb-reset-btn" data-id="<?php echo (int)$t['id']; ?>" title="Vrátit do automatického párování"><i class="fas fa-rotate-left"></i></button>
                    <?php elseif (in_array((string)$t['match_status'], ['auto', 'manual'], true)): ?>
                        <button type="button" class="btn btn-sm btn-white border text-danger kb-unmatch-btn" data-id="<?php echo (int)$t['id']; ?>" title="Zrušit párování (vrátí fakturu na nezaplacenou a platbu vyřadí z automatu)"><i class="fas fa-link-slash"></i></button>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php if ($pages > 1): ?>
<nav class="mt-3">
    <ul class="pagination pagination-sm justify-content-center">
        <?php
        $qs = function ($p) use ($fDir, $fMatch, $fFrom, $fTo, $sort) {
            // stránkování nese filtr i aktivní řazení (v4.6.0)
            return 'banka.php?' . http_build_query(array_filter(array_merge(['smer' => $fDir, 'match' => $fMatch, 'from' => $fFrom, 'to' => $fTo], crmSortQueryParams($sort), ['p' => $p]), fn($v) => $v !== '' && $v !== null));
        };
        $s = max(1, $page - 3); $e = min($pages, $page + 3);
        ?>
        <li class="page-item <?php echo $page <= 1 ? 'disabled' : ''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($qs(max(1, $page - 1))); ?>">‹</a></li>
        <?php for ($i = $s; $i <= $e; $i++): ?>
            <li class="page-item <?php echo $i === $page ? 'active' : ''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($qs($i)); ?>"><?php echo $i; ?></a></li>
        <?php endfor; ?>
        <li class="page-item <?php echo $page >= $pages ? 'disabled' : ''; ?>"><a class="page-link" href="<?php echo htmlspecialchars($qs(min($pages, $page + 1))); ?>">›</a></li>
    </ul>
</nav>
<?php endif; ?>

<!-- ruční párování -->
<div class="modal fade" id="kbMatchModal" tabindex="-1">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content glass-card">
            <div class="modal-header">
                <h5 class="modal-title"><i class="fas fa-link me-2 text-success"></i>Spárovat platbu s fakturou</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="kbMatchTx">
                <div class="alert alert-info border-0 py-2 small">Platba: <strong id="kbMatchAmount"></strong> — faktura se označí jako <strong>ZAPLACENÁ</strong> jen když ji platba uhradí celou. Menší platba se zapíše jako <strong>částečná</strong> a u faktury zůstane zbytek k úhradě.</div>
                <label class="form-label small">Nezaplacená faktura</label>
                <input type="search" id="kbMatchSearch" class="form-control form-control-sm mb-2" placeholder="Hledat číslo faktury nebo částku…" autocomplete="off">
                <select id="kbMatchInvoice" class="form-select" size="8"></select>
                <div class="small text-white-50 mt-1" id="kbMatchCount"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal"><?php echo __('cancel'); ?></button>
                <button type="button" class="btn btn-success" id="kbMatchConfirm"><i class="fas fa-link me-1"></i>Spárovat a označit zaplaceno</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var CSRF = '<?php echo $_SESSION['csrf_token'] ?? ''; ?>';

    function doSync(force) {
        var btn = document.getElementById('kbSyncBtn');
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Stahuji pohyby…';
        var fd = new FormData();
        fd.append('action', 'sync');
        fd.append('csrf_token', CSRF);
        if (force) { fd.append('force', '1'); }
        fetch('api/kb_sync.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d.success) { location.reload(); return; }
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-rotate me-2"></i>Synchronizovat';
                <?php if (hasPermission('admin_access')): ?>
                // throttle šetří tarif KB — vynucení jen po výslovném potvrzení admina
                if (d.throttled && !force) {
                    showConfirm(String(d.message || '') + ' Vynutit synchronizaci hned? (počítá se do tarifu KB)', function () { doSync(true); });
                    return;
                }
                <?php endif; ?>
                showAlert(String(d.message || 'Synchronizace selhala.').replace(/</g, '&lt;'));
            })
            .catch(function () {
                btn.disabled = false;
                btn.innerHTML = '<i class="fas fa-rotate me-2"></i>Synchronizovat';
                showAlert('Síťová chyba.');
            });
    }
    // v režimu GPC výpisů tlačítko Synchronizovat na stránce není — bez téhle kontroly
    // spadl celý skript a nefungovalo ani párování, rušení párování a nahrání výpisu (QA 12/2026)
    var kbSyncBtn = document.getElementById('kbSyncBtn');
    if (kbSyncBtn) { kbSyncBtn.addEventListener('click', function () { doSync(false); }); }

    var matchModal = null;
    // seznam faktur se filtruje v prohlížeči — u stovek otevřených faktur by jinak
    // obsluha hledala tu správnou očima v dlouhém rolovacím seznamu
    var INVOICES = <?php echo json_encode(array_map(function ($i) {
        $info = afxInvoicePaymentInfo($i);
        return ['id' => (int)$i['id'], 'n' => (string)$i['invoice_number'],
                'a' => $info['remaining'] > 0 ? $info['remaining'] : $info['total'],
                'p' => $info['partial'] ? $info['paid'] : 0, 't' => $info['total']];
    }, $openInvoices), JSON_UNESCAPED_UNICODE); ?>;

    function renderInvoices(query, preselect) {
        var sel = document.getElementById('kbMatchInvoice');
        var q = String(query || '').trim().toLowerCase();
        var list = INVOICES.filter(function (i) {
            if (!q) { return true; }
            return i.n.toLowerCase().indexOf(q) >= 0 || String(Math.round(i.a)).indexOf(q.replace(/\s/g, '')) >= 0;
        });
        sel.innerHTML = '';
        list.slice(0, 200).forEach(function (i) {
            var o = document.createElement('option');
            o.value = String(i.id);
            o.textContent = i.n + ' — ' + new Intl.NumberFormat('cs-CZ').format(i.a) + ' Kč'
                + (i.p ? ' (zbývá; už zaplaceno ' + new Intl.NumberFormat('cs-CZ').format(i.p) + ' z ' + new Intl.NumberFormat('cs-CZ').format(i.t) + ')' : '');
            sel.appendChild(o);
        });
        document.getElementById('kbMatchCount').textContent =
            list.length ? ('Nabízeno faktur: ' + Math.min(list.length, 200) + (list.length > 200 ? ' z ' + list.length : '')) : 'Žádná faktura neodpovídá hledání.';
        if (preselect && Array.prototype.some.call(sel.options, function (o) { return o.value === preselect; })) { sel.value = preselect; }
        else { sel.value = ''; }
    }
    document.getElementById('kbMatchSearch').addEventListener('input', function () { renderInvoices(this.value, null); });

    $(document).on('click', '.kb-match-btn', function () {
        document.getElementById('kbMatchTx').value = this.dataset.id;
        document.getElementById('kbMatchAmount').textContent = new Intl.NumberFormat('cs-CZ').format(this.dataset.amount) + ' Kč';
        // předvybrat navrženou fakturu (žluté „k prověření"), jinak nutit výběr
        var suggest = this.dataset.suggest || '';
        document.getElementById('kbMatchSearch').value = '';
        renderInvoices('', suggest !== '0' ? suggest : null);
        matchModal = bootstrap.Modal.getOrCreateInstance(document.getElementById('kbMatchModal'));
        matchModal.show();
    });
    document.getElementById('kbMatchConfirm').addEventListener('click', function () {
        if (!document.getElementById('kbMatchInvoice').value) { showAlert('Vyber fakturu, se kterou se má platba spárovat.'); return; }
        $.post('api/kb_match.php', {
            action: 'match',
            tx_id: document.getElementById('kbMatchTx').value,
            invoice_id: document.getElementById('kbMatchInvoice').value,
            csrf_token: CSRF
        }, function (res) {
            if (res.success) {
                if (res.remaining > 0) { showAlert(String(res.message || ''), function () { location.reload(); }); }
                else { location.reload(); }
            } else { showAlert('Chyba: ' + String(res.message || '').replace(/</g, '&lt;')); }
        }).fail(function () { showAlert('Párování selhalo — zkus to znovu.'); });
    });
    $(document).on('click', '.kb-reset-btn', function () {
        var id = this.dataset.id;
        showConfirm('Vrátit platbu do automatického párování? Systém ji při další synchronizaci znovu vyhodnotí.', function () {
            $.post('api/kb_match.php', { action: 'reset', tx_id: id, csrf_token: CSRF }, function (res) {
                if (res.success) { location.reload(); }
                else { showAlert('Chyba: ' + String(res.message || '').replace(/</g, '&lt;')); }
            }).fail(function () { showAlert('Nepovedlo se.'); });
        });
    });
    $(document).on('click', '.kb-unmatch-btn', function () {
        var id = this.dataset.id;
        showConfirm('Zrušit párování? Faktura se vrátí mezi nezaplacené a platba se vyřadí z automatického párování (aby ji systém sám znovu nespároval).', function () {
            $.post('api/kb_match.php', { action: 'unmatch', tx_id: id, csrf_token: CSRF }, function (res) {
                if (res.success) { location.reload(); }
                else { showAlert('Chyba: ' + String(res.message || '').replace(/</g, '&lt;')); }
            }).fail(function () { showAlert('Zrušení selhalo.'); });
        });
    });
})();
</script>

<script>
(function () {
    var f = document.getElementById('gpcFile');
    if (!f) { return; }
    f.addEventListener('change', function () {
        if (!f.files || !f.files[0]) { return; }
        var fd = new FormData();
        fd.append('file', f.files[0]);
        fd.append('csrf_token', (document.querySelector('meta[name="csrf-token"]') || {}).content || '');
        var lbl = f.parentNode; lbl.classList.add('disabled');
        fetch('api/bank_gpc_import.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.ok) {
                    alert('Výpis nahrán: ' + d.rows + ' pohybů (nových ' + d.new + ').\nSpárováno faktur: ' + d.matched + ', k prověření: ' + d.review + ', e-shop objednávek: ' + d.eshop + '.');
                    location.reload();
                } else { alert((d && d.error) || 'Nahrání se nepovedlo.'); lbl.classList.remove('disabled'); }
            })
            .catch(function () { alert('Síťová chyba — výpis se nenahrál.'); lbl.classList.remove('disabled'); });
        f.value = '';
    });
})();
</script>
<?php require_once 'includes/footer.php'; ?>
